<?php
// Shipment-tracking details for TP Invoices (courier name, AWB/tracking
// number, expected delivery date, remarks), entered by the Track login —
// separate from tp_courier_payments (which tracks the TP's OWN courier
// payment proof for a purchase order, not the company's outbound shipment of
// an invoice). One tracking row per tp_invoice; every edit after the first
// save is logged field-by-field into tp_invoice_tracking_history so "what
// changed, by whom, when" can be shown back to the Track user.

function ensureInvoiceTrackingTables($db) {
    $db->query("CREATE TABLE IF NOT EXISTS tp_invoice_tracking (
        id INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        tp_invoice_id INT(10) UNSIGNED NOT NULL,
        courier_name VARCHAR(150) DEFAULT NULL,
        carrier_code INT(10) DEFAULT NULL,
        tracking_number VARCHAR(100) DEFAULT NULL,
        expected_delivery_date DATE DEFAULT NULL,
        remarks VARCHAR(500) DEFAULT NULL,
        created_by VARCHAR(100) DEFAULT NULL,
        updated_by VARCHAR(100) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY idx_tit_invoice (tp_invoice_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $hasCarrierCode = $db->query("SHOW COLUMNS FROM tp_invoice_tracking LIKE 'carrier_code'");
    if ($hasCarrierCode && $hasCarrierCode->num_rows === 0) {
        $db->query("ALTER TABLE tp_invoice_tracking ADD COLUMN carrier_code INT(10) DEFAULT NULL AFTER courier_name");
    }

    // Some carriers (confirmed: a postal-service style carrier rejected our
    // register call with "The 'param' field is required for this tracking.
    // Please provide postal code.") need an extra free-text value alongside
    // the tracking number itself — 17Track's own docs describe this as a
    // single string carrying whatever that carrier needs: a postal code, the
    // last 4 digits of a phone number, or a carrier-specific prefixed code
    // (e.g. "FR-1000AA" for PostNL). Defaults to the TP's own delivery
    // pincode when first opening the modal (see invoice-tracking.php /
    // updated-tracking.php), editable since the exact value needed varies by
    // carrier.
    $hasCarrierParam = $db->query("SHOW COLUMNS FROM tp_invoice_tracking LIKE 'carrier_param'");
    if ($hasCarrierParam && $hasCarrierParam->num_rows === 0) {
        $db->query("ALTER TABLE tp_invoice_tracking ADD COLUMN carrier_param VARCHAR(50) DEFAULT NULL AFTER carrier_code");
    }

    // The courier's own live status, cached from the last successful
    // "Check Status" / "Track Your Order" call (see recordTrackingCheckResult
    // below) — NOT re-fetched from 17Track on every page load, to avoid
    // burning API quota just to render the Updated Tracking Details list.
    // Used to split that list into Pending Entry / In Progress / Delivered.
    $hasLastStatus = $db->query("SHOW COLUMNS FROM tp_invoice_tracking LIKE 'last_status'");
    if ($hasLastStatus && $hasLastStatus->num_rows === 0) {
        $db->query("ALTER TABLE tp_invoice_tracking ADD COLUMN last_status VARCHAR(50) DEFAULT NULL AFTER remarks");
        $db->query("ALTER TABLE tp_invoice_tracking ADD COLUMN last_status_label VARCHAR(100) DEFAULT NULL AFTER last_status");
        $db->query("ALTER TABLE tp_invoice_tracking ADD COLUMN last_checked_at DATETIME DEFAULT NULL AFTER last_status_label");
    }

    $db->query("CREATE TABLE IF NOT EXISTS tp_invoice_tracking_history (
        id INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        tracking_id INT(10) UNSIGNED NOT NULL,
        field_name VARCHAR(50) NOT NULL,
        old_value VARCHAR(500) DEFAULT NULL,
        new_value VARCHAR(500) DEFAULT NULL,
        changed_by VARCHAR(100) DEFAULT NULL,
        changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_tith_tracking (tracking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

// Human-friendly label for each trackable field, reused by both the history
// display and the diffing below.
function invoiceTrackingFieldLabels() {
    return [
        'courier_name'            => 'Courier Name',
        'carrier_code'            => 'Carrier (17Track)',
        'carrier_param'           => 'Postal Code / Extra Param',
        'tracking_number'         => 'Tracking / AWB Number',
        'expected_delivery_date'  => 'Expected Delivery Date',
        'remarks'                 => 'Remarks',
    ];
}

// Inserts a new tracking row, or updates an existing one — diffing every
// trackable field against its current value first and writing one history
// row per field that actually changed (not fired on the very first save,
// since there's nothing to compare against yet).
function saveInvoiceTracking($db, $tpInvoiceId, array $fields, $actorName) {
    ensureInvoiceTrackingTables($db);

    $labels = invoiceTrackingFieldLabels();
    $clean = [];
    foreach ($labels as $key => $label) {
        $clean[$key] = isset($fields[$key]) && $fields[$key] !== '' ? trim($fields[$key]) : null;
    }
    if ($clean['carrier_code'] !== null) {
        $clean['carrier_code'] = (int)$clean['carrier_code'];
    }

    $existingStmt = $db->prepare("SELECT * FROM tp_invoice_tracking WHERE tp_invoice_id = ?");
    $existingStmt->bind_param('i', $tpInvoiceId);
    $existingStmt->execute();
    $existing = $existingStmt->get_result()->fetch_assoc();
    $existingStmt->close();

    if ($existing) {
        $changes = [];
        foreach ($labels as $key => $label) {
            $oldVal = $existing[$key];
            $newVal = $clean[$key];
            if ((string)$oldVal !== (string)$newVal) {
                $changes[] = [$key, $oldVal, $newVal];
            }
        }

        $stmt = $db->prepare("
            UPDATE tp_invoice_tracking
            SET courier_name = ?, carrier_code = ?, carrier_param = ?, tracking_number = ?, expected_delivery_date = ?, remarks = ?, updated_by = ?
            WHERE tp_invoice_id = ?
        ");
        $stmt->bind_param('sisssssi', $clean['courier_name'], $clean['carrier_code'], $clean['carrier_param'], $clean['tracking_number'], $clean['expected_delivery_date'], $clean['remarks'], $actorName, $tpInvoiceId);
        $stmt->execute();
        $stmt->close();

        if (!empty($changes)) {
            $histStmt = $db->prepare("
                INSERT INTO tp_invoice_tracking_history (tracking_id, field_name, old_value, new_value, changed_by)
                VALUES (?, ?, ?, ?, ?)
            ");
            foreach ($changes as [$field, $oldVal, $newVal]) {
                $trackingId = (int)$existing['id'];
                $histStmt->bind_param('issss', $trackingId, $field, $oldVal, $newVal, $actorName);
                $histStmt->execute();
            }
            $histStmt->close();
        }
        return (int)$existing['id'];
    }

    $stmt = $db->prepare("
        INSERT INTO tp_invoice_tracking (tp_invoice_id, courier_name, carrier_code, carrier_param, tracking_number, expected_delivery_date, remarks, created_by, updated_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param('isissssss', $tpInvoiceId, $clean['courier_name'], $clean['carrier_code'], $clean['carrier_param'], $clean['tracking_number'], $clean['expected_delivery_date'], $clean['remarks'], $actorName, $actorName);
    $stmt->execute();
    $newId = $db->insert_id;
    $stmt->close();
    return (int)$newId;
}

require_once __DIR__ . '/../../shared/DispatchSlipSettings.php';

// Product/box breakdown for a batch of TP invoices, keyed by invoice id —
// reuses the Dispatch Slip's own dispatchSlipComputeBoxes() (shared/Dispatch
// SlipSettings.php) so the box/carton totals shown here are IDENTICAL to
// what the printed Dispatch Slip shows, including its "Stage 2" pooling of
// leftover packs from different products into shared physical boxes (a
// per-line 0-boxes result, e.g. 30 packs of a 50-per-carton product, can
// still combine with another line's leftover into a real box overall —
// a naive per-line-only calculation, used here before, undercounts boxes
// whenever that pooling applies).
function getInvoiceProductSummaries($db, array $invoiceIds) {
    $summaries = [];
    if (empty($invoiceIds)) return $summaries;

    $placeholders = implode(',', array_fill(0, count($invoiceIds), '?'));
    $types = str_repeat('i', count($invoiceIds));
    $stmt = $db->prepare("
        SELECT tpii.tp_invoice_id, tpii.quantity, tpii.rate, p.productName, p.hsn, p.packs_per_carton
        FROM tp_invoice_items tpii
        JOIN products p ON p.id = tpii.product_id
        WHERE tpii.tp_invoice_id IN ($placeholders)
        ORDER BY tpii.id
    ");
    $stmt->bind_param($types, ...$invoiceIds);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $itemsByInvoice = [];
    foreach ($items as $item) {
        $itemsByInvoice[(int)$item['tp_invoice_id']][] = $item;
    }

    foreach ($itemsByInvoice as $invId => $invItems) {
        $poItems = [];
        foreach ($invItems as $item) {
            $ppc = $item['packs_per_carton'];
            $poItems[] = [
                'qty'              => (int)$item['quantity'],
                'productName'      => $item['productName'],
                'packs_per_carton' => ($ppc !== null && $ppc !== '' && (int)$ppc > 0) ? (int)$ppc : null,
            ];
        }
        $computed = dispatchSlipComputeBoxes($db, $poItems);

        $hasCartonData = false;
        $lines = [];
        foreach ($invItems as $i => $item) {
            $qty = (int)$item['quantity'];
            $ppc = $poItems[$i]['packs_per_carton'];
            $cartons = null;
            if ($ppc !== null) {
                $hasCartonData = true;
                $cartons = intdiv($qty, $ppc);
            }
            $lines[] = [
                'name'             => $item['productName'],
                'hsn'              => $item['hsn'],
                'qty'              => $qty,
                'rate'             => (float)$item['rate'],
                'amount'           => $qty * (float)$item['rate'],
                'packs_per_carton' => $ppc,
                'cartons'          => $cartons,
                'box_text'         => $poItems[$i]['box_display'] !== '—' ? $poItems[$i]['box_display'] : null,
            ];
        }

        $summaries[$invId] = [
            'lines'               => $lines,
            'total_boxes'         => $computed['TotalBoxes'],
            'total_boxes_display' => $computed['TotalBoxesDisplay'],
            'has_carton_data'     => $hasCartonData,
        ];
    }
    return $summaries;
}

// Caches the courier's live status against the tracking row, right after any
// successful 17Track check (from either track17-check-ajax.php's "Check
// Status" or territory-partner/track-order-check-ajax.php's "Track Your
// Order") — a silent background update, not a user-editable field, so it
// does not go through saveInvoiceTracking()'s history diffing.
function recordTrackingCheckResult($db, $tpInvoiceId, ?string $status, ?string $statusLabel) {
    ensureInvoiceTrackingTables($db);
    $stmt = $db->prepare("
        UPDATE tp_invoice_tracking
        SET last_status = ?, last_status_label = ?, last_checked_at = NOW()
        WHERE tp_invoice_id = ?
    ");
    $stmt->bind_param('ssi', $status, $statusLabel, $tpInvoiceId);
    $stmt->execute();
    $stmt->close();
}

function getInvoiceTrackingHistory($db, $trackingId) {
    $stmt = $db->prepare("
        SELECT field_name, old_value, new_value, changed_by, changed_at
        FROM tp_invoice_tracking_history
        WHERE tracking_id = ?
        ORDER BY changed_at DESC, id DESC
    ");
    $stmt->bind_param('i', $trackingId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

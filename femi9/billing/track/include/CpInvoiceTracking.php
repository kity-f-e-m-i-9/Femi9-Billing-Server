<?php
// Shipment-tracking details for CP (Channel Partner) Invoices — mirrors
// InvoiceTracking.php's tp_invoice_tracking system exactly, but keyed on
// cp_invoice_id against its own separate tables, so the already-live TP/Track
// tracking feature (tp_invoice_tracking / tp_invoice_tracking_history) is
// never touched by this CP extension.

function ensureCpInvoiceTrackingTables($db) {
    $db->query("CREATE TABLE IF NOT EXISTS cp_invoice_tracking (
        id INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        cp_invoice_id INT(10) UNSIGNED NOT NULL,
        courier_name VARCHAR(150) DEFAULT NULL,
        carrier_code INT(10) DEFAULT NULL,
        carrier_param VARCHAR(50) DEFAULT NULL,
        tracking_number VARCHAR(100) DEFAULT NULL,
        expected_delivery_date DATE DEFAULT NULL,
        remarks VARCHAR(500) DEFAULT NULL,
        last_status VARCHAR(50) DEFAULT NULL,
        last_status_label VARCHAR(100) DEFAULT NULL,
        last_checked_at DATETIME DEFAULT NULL,
        created_by VARCHAR(100) DEFAULT NULL,
        updated_by VARCHAR(100) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY idx_cit_invoice (cp_invoice_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $db->query("CREATE TABLE IF NOT EXISTS cp_invoice_tracking_history (
        id INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        tracking_id INT(10) UNSIGNED NOT NULL,
        field_name VARCHAR(50) NOT NULL,
        old_value VARCHAR(500) DEFAULT NULL,
        new_value VARCHAR(500) DEFAULT NULL,
        changed_by VARCHAR(100) DEFAULT NULL,
        changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_cith_tracking (tracking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

function cpInvoiceTrackingFieldLabels() {
    return [
        'courier_name'            => 'Courier Name',
        'carrier_code'            => 'Carrier (17Track)',
        'carrier_param'           => 'Postal Code / Extra Param',
        'tracking_number'         => 'Tracking / AWB Number',
        'expected_delivery_date'  => 'Expected Delivery Date',
        'remarks'                 => 'Remarks',
    ];
}

function saveCpInvoiceTracking($db, $cpInvoiceId, array $fields, $actorName) {
    ensureCpInvoiceTrackingTables($db);

    $labels = cpInvoiceTrackingFieldLabels();
    $clean = [];
    foreach ($labels as $key => $label) {
        $clean[$key] = isset($fields[$key]) && $fields[$key] !== '' ? trim($fields[$key]) : null;
    }
    if ($clean['carrier_code'] !== null) {
        $clean['carrier_code'] = (int)$clean['carrier_code'];
    }

    $existingStmt = $db->prepare("SELECT * FROM cp_invoice_tracking WHERE cp_invoice_id = ?");
    $existingStmt->bind_param('i', $cpInvoiceId);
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
            UPDATE cp_invoice_tracking
            SET courier_name = ?, carrier_code = ?, carrier_param = ?, tracking_number = ?, expected_delivery_date = ?, remarks = ?, updated_by = ?
            WHERE cp_invoice_id = ?
        ");
        $stmt->bind_param('sisssssi', $clean['courier_name'], $clean['carrier_code'], $clean['carrier_param'], $clean['tracking_number'], $clean['expected_delivery_date'], $clean['remarks'], $actorName, $cpInvoiceId);
        $stmt->execute();
        $stmt->close();

        if (!empty($changes)) {
            $histStmt = $db->prepare("
                INSERT INTO cp_invoice_tracking_history (tracking_id, field_name, old_value, new_value, changed_by)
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
        INSERT INTO cp_invoice_tracking (cp_invoice_id, courier_name, carrier_code, carrier_param, tracking_number, expected_delivery_date, remarks, created_by, updated_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param('isissssss', $cpInvoiceId, $clean['courier_name'], $clean['carrier_code'], $clean['carrier_param'], $clean['tracking_number'], $clean['expected_delivery_date'], $clean['remarks'], $actorName, $actorName);
    $stmt->execute();
    $newId = $db->insert_id;
    $stmt->close();
    return (int)$newId;
}

require_once __DIR__ . '/../../shared/DispatchSlipSettings.php';

// Product/box breakdown for a batch of CP invoices, keyed by invoice id —
// same dispatchSlipComputeBoxes()-based approach as getInvoiceProductSummaries()
// (InvoiceTracking.php), just reading cp_invoice_items instead of tp_invoice_items.
function getCpInvoiceProductSummaries($db, array $invoiceIds) {
    $summaries = [];
    if (empty($invoiceIds)) return $summaries;

    $placeholders = implode(',', array_fill(0, count($invoiceIds), '?'));
    $types = str_repeat('i', count($invoiceIds));
    $stmt = $db->prepare("
        SELECT cpii.cp_invoice_id, cpii.quantity, cpii.rate, p.productName, p.hsn, p.packs_per_carton
        FROM cp_invoice_items cpii
        JOIN products p ON p.id = cpii.product_id
        WHERE cpii.cp_invoice_id IN ($placeholders)
        ORDER BY cpii.id
    ");
    $stmt->bind_param($types, ...$invoiceIds);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $itemsByInvoice = [];
    foreach ($items as $item) {
        $itemsByInvoice[(int)$item['cp_invoice_id']][] = $item;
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

function recordCpTrackingCheckResult($db, $cpInvoiceId, ?string $status, ?string $statusLabel) {
    ensureCpInvoiceTrackingTables($db);
    $stmt = $db->prepare("
        UPDATE cp_invoice_tracking
        SET last_status = ?, last_status_label = ?, last_checked_at = NOW()
        WHERE cp_invoice_id = ?
    ");
    $stmt->bind_param('ssi', $status, $statusLabel, $cpInvoiceId);
    $stmt->execute();
    $stmt->close();
}

function getCpInvoiceTrackingHistory($db, $trackingId) {
    $stmt = $db->prepare("
        SELECT field_name, old_value, new_value, changed_by, changed_at
        FROM cp_invoice_tracking_history
        WHERE tracking_id = ?
        ORDER BY changed_at DESC, id DESC
    ");
    $stmt->bind_param('i', $trackingId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

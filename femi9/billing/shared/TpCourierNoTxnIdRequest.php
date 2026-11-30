<?php
/**
 * "No Transaction ID" courier-payment exceptions — 2026-11-28, user-requested.
 *
 * upload-courier-payment-screenshot.php normally outright REJECTS any
 * screenshot with no readable transaction/reference ID (no ID = no proof,
 * confirmed business decision — see that file's own comments). This is a
 * one-time, Company-approved exception for a TP whose real payment genuinely
 * has no transaction ID to show (e.g. a cash/offline courier payment) — once
 * Company approves this request, that TP's NEXT screenshot upload (for the
 * same product_type, and the same po_id when this is a post-submission
 * retry) is allowed through to the normal 'pending_review' state without the
 * transaction-ID check, instead of being auto-rejected. It is still subject
 * to every OTHER check (amount, recipient, duplicate-image) — this only
 * waives the "must show a transaction ID" rule, and only once: the request
 * is marked used the moment it lets a screenshot through, so it never
 * silently reopens the door for a future, unrelated payment.
 */

function tpEnsureCourierNoTxnIdRequestTable(mysqli $db): void
{
    $db->query("
        CREATE TABLE IF NOT EXISTS tp_courier_no_txnid_requests (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          territory_partner_id INT UNSIGNED NOT NULL,
          product_type ENUM('napkin','diaper') NOT NULL,
          po_id INT UNSIGNED NULL,
          note VARCHAR(500) NULL,
          status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
          reviewed_by_name VARCHAR(255) NULL,
          rejection_reason VARCHAR(500) NULL,
          reviewed_at TIMESTAMP NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          applied_at TIMESTAMP NULL,
          KEY idx_tcntr_tp (territory_partner_id, status),
          KEY idx_tcntr_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
}

/**
 * Creates a new pending request. $poId is null for a pre-submission cart
 * (matches the same po_id-IS-NULL "unlinked pool" convention
 * tp_courier_payments itself uses), or a real po_id for a post-submission
 * retry (company rejected the original courier payment, TP is re-paying
 * against that same already-submitted order).
 */
function tpCourierNoTxnIdRequestCreate(mysqli $db, int $tpId, string $productType, ?int $poId, string $note): int
{
    $stmt = $db->prepare("
        INSERT INTO tp_courier_no_txnid_requests (territory_partner_id, product_type, po_id, note, status)
        VALUES (?, ?, ?, ?, 'pending')
    ");
    $stmt->bind_param('isis', $tpId, $productType, $poId, $note);
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();
    return $id;
}

/**
 * The TP's own most recent request for this exact scope (product_type +
 * po_id), regardless of status — drives the "Request / Pending / Approved /
 * Rejected" button state shown on pay-courier-payment.php. Null $poId must
 * match a NULL po_id row (not "any po_id"), same identity-based matching
 * posture as tp_courier_amount_requests.
 */
function tpCourierNoTxnIdRequestGetLatest(mysqli $db, int $tpId, string $productType, ?int $poId): ?array
{
    $sql = "SELECT * FROM tp_courier_no_txnid_requests
            WHERE territory_partner_id = ? AND product_type = ? AND po_id " . ($poId === null ? 'IS NULL' : '= ?') . "
            ORDER BY created_at DESC LIMIT 1";
    $stmt = $db->prepare($sql);
    if ($poId === null) {
        $stmt->bind_param('is', $tpId, $productType);
    } else {
        $stmt->bind_param('isi', $tpId, $productType, $poId);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * An approved, not-yet-consumed request for this exact scope — what
 * upload-courier-payment-screenshot.php actually checks before waiving the
 * transaction-ID requirement. applied_at IS NULL means it hasn't been used
 * by an earlier screenshot yet.
 */
function tpCourierNoTxnIdRequestGetActiveApproved(mysqli $db, int $tpId, string $productType, ?int $poId): ?array
{
    $sql = "SELECT * FROM tp_courier_no_txnid_requests
            WHERE territory_partner_id = ? AND product_type = ? AND po_id " . ($poId === null ? 'IS NULL' : '= ?') . "
              AND status = 'approved' AND applied_at IS NULL
            ORDER BY created_at DESC LIMIT 1";
    $stmt = $db->prepare($sql);
    if ($poId === null) {
        $stmt->bind_param('is', $tpId, $productType);
    } else {
        $stmt->bind_param('isi', $tpId, $productType, $poId);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Consumes the approval — called once the screenshot it waived for is saved. */
function tpCourierNoTxnIdRequestMarkApplied(mysqli $db, int $requestId): void
{
    $stmt = $db->prepare("UPDATE tp_courier_no_txnid_requests SET applied_at = NOW() WHERE id = ?");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $stmt->close();
}

function tpCourierNoTxnIdRequestReview(mysqli $db, int $requestId, string $status, string $reviewerName, ?string $rejectionReason): bool
{
    $stmt = $db->prepare("
        UPDATE tp_courier_no_txnid_requests
        SET status = ?, reviewed_by_name = ?, rejection_reason = ?, reviewed_at = NOW()
        WHERE id = ? AND status = 'pending'
    ");
    $stmt->bind_param('sssi', $status, $reviewerName, $rejectionReason, $requestId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok;
}

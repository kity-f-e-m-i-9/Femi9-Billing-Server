<?php require_once __DIR__ . '/../shared/safe-upload.php';
include("checksession.php");
include("config.php");
error_reporting(0);

require_once __DIR__ . '/include/PoScreenshotHelper.php';
require_once __DIR__ . '/../shared/OcrService.php';
require_once __DIR__ . '/../shared/PaymentScreenshotParser.php';
require_once __DIR__ . '/../shared/ClaudeVisionService.php';
require_once __DIR__ . '/../shared/TpProductType.php';
require_once __DIR__ . '/../shared/TpCourierPayment.php';
require_once __DIR__ . '/../shared/TpCourierAmountRequest.php';
require_once __DIR__ . '/../shared/TpCourierNoTxnIdRequest.php';

header('Content-Type: application/json');

// Phrases a FAILED/incomplete UPI transaction screen shows — checked before
// anything else, since a failed payment is never valid proof no matter what
// amount/UPI-ID text also happens to appear on the same error screen (e.g.
// "You've exceeded the bank limit for this payment" still shows the intended
// amount and payee, but the money never actually moved). Declared up here,
// not down near where it's used — a top-level `const` (unlike a `function`)
// is NOT hoisted in PHP, it's bound in file execution order; the OCR
// fallback path (courierClassifyFromOcr(), reached whenever Claude Vision is
// unavailable) called this before the const's original position further
// down had actually executed, throwing "Undefined constant" — a real fatal
// error on every single upload while Claude Vision was down. Confirmed
// 2026-09-04.
const TP_COURIER_FAILURE_PHRASES = [
    'not been debited', 'transaction failed', 'payment failed', 'payment unsuccessful',
    'could not be completed', "couldn't be completed", 'exceeded the bank limit',
    'please try again', 'retry with a smaller amount',
];

function respond(array $payload, int $httpCode = 200): void {
    http_response_code($httpCode);
    echo json_encode($payload);
    exit;
}

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
            http_response_code(200);
        }
        echo json_encode([
            'success' => false,
            'message' => 'Upload could not be processed automatically. Please try again, or contact support if this keeps happening.',
        ]);
    }
});

$tp_id = (int)$Login_user_IDvl;
$productType = tpResolveProductType($_POST['product_type'] ?? null);
$totalBoxes = (int)($_POST['total_boxes'] ?? 0);
$totalCovers = (int)($_POST['total_covers'] ?? 0);
$requiredAmount = round((float)($_POST['required_amount'] ?? 0), 2);
$po_id = (int)($_POST['po_id'] ?? 0);

tpEnsureCourierPaymentTables($db_conn);

// Re-derive the required amount server-side, never trusting the client-
// submitted total_boxes/required_amount (a courtesy echo of what the page
// already showed) — same never-trust-the-client posture as
// purchase-order-action.php. Two sources depending on which mode this
// upload is for (see pay-courier-payment.php's own po_id branch): an
// already-submitted PO's real saved line items, or the pre-submission
// cart's session draft.
if ($po_id > 0) {
    $poOwnStmt = $db_conn->prepare("SELECT product_type, status FROM tp_purchase_orders WHERE id = ? AND territory_partner_id = ?");
    $poOwnStmt->bind_param('ii', $po_id, $tp_id);
    $poOwnStmt->execute();
    $poOwnRow = $poOwnStmt->get_result()->fetch_assoc();
    $poOwnStmt->close();

    if (!$poOwnRow || $poOwnRow['status'] !== 'waiting') {
        respond(['success' => false, 'message' => 'This purchase order is not available for a courier payment retry.'], 400);
    }
    $productType = $poOwnRow['product_type'];

    tpEnsurePickupColumn($db_conn);
    $poItemsStmt = $db_conn->prepare("SELECT product_id, qty, delivery_method FROM tp_purchase_order_items WHERE po_id = ?");
    $poItemsStmt->bind_param('i', $po_id);
    $poItemsStmt->execute();
    $items = [];
    foreach ($poItemsStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $it) {
        if (($it['delivery_method'] ?? 'courier') === 'pickup') continue;
        $items[] = ['pid' => (int)$it['product_id'], 'qty' => (int)$it['qty']];
    }
    $poItemsStmt->close();

    $shipment = tpCourierComputeShipmentForItems($db_conn, $items);
    $totalBoxes = $shipment['boxes'];
    $totalCovers = $shipment['covers'];
    $requiredAmount = tpCourierComputeAmount($db_conn, $productType, $totalBoxes, $totalCovers);
} else {
    $draft = $_SESSION['po_draft_' . $tp_id] ?? null;
    if ($draft && !empty($draft['lines'])) {
        $items = [];
        foreach ($draft['lines'] as $l) {
            if (($l['method'] ?? 'courier') === 'pickup') continue;
            $items[] = ['pid' => (int)$l['pr_id'], 'qty' => (int)$l['qty']];
        }
        $shipment = tpCourierComputeShipmentForItems($db_conn, $items);
        $totalBoxes = $shipment['boxes'];
        $totalCovers = $shipment['covers'];
        $requiredAmount = tpCourierComputeAmount($db_conn, $productType, $totalBoxes, $totalCovers);

        // Same BDM-approved override pay-courier-payment.php shows the TP,
        // resolved through the same session-draft id flag (never by
        // TP/type/box-cover matching — see stash-po-draft.php) — without
        // this, a screenshot for the approved (lower) amount would fail to
        // match the raw calculated amount and get wrongly flagged.
        tpEnsureCourierAmountRequestTable($db_conn);
        $courierRequestId = $draft['courier_request_id'] ?? null;
        $amountRequest = $courierRequestId ? tpCourierAmountRequestGetById($db_conn, (int)$courierRequestId, $tp_id) : null;
        if ($amountRequest && $amountRequest['status'] === 'approved') {
            $requiredAmount = (float)$amountRequest['approved_amount'];
        }
    }
}

// Whatever UPI ID/payee name is currently configured on the settings page —
// the recipient check below verifies the screenshot's payee against THIS
// exact ID or name (never a hardcoded name), since it can change any time
// the company updates it.
$courierUpiDetails = tpCourierGetUpiDetails($db_conn);
$expectedUpi = $courierUpiDetails['upi_id'];
$expectedPayeeName = $courierUpiDetails['payee_name'];
$expectedPayeeNameAlt = $courierUpiDetails['payee_name_alt'];

if ($po_id > 0) {
    $countStmt = $db_conn->prepare("SELECT COUNT(*) AS cnt FROM tp_courier_payments WHERE po_id = ?");
    $countStmt->bind_param('i', $po_id);
} else {
    $countStmt = $db_conn->prepare(
        "SELECT COUNT(*) AS cnt FROM tp_courier_payments WHERE territory_partner_id = ? AND product_type = ? AND po_id IS NULL"
    );
    $countStmt->bind_param('is', $tp_id, $productType);
}
$countStmt->execute();
$existingCount = (int)($countStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$countStmt->close();

if ($existingCount >= 5) {
    respond(['success' => false, 'message' => 'You can upload a maximum of 5 screenshots.'], 400);
}

// A TP can split the courier amount across multiple screenshots (e.g. two
// separate UPI payments of ₹450 + ₹30 for a ₹480 total) — each one is
// checked against what's still OWED (required minus the pool already built
// from earlier pending_review/accepted screenshots), not the full required
// amount, otherwise every screenshot after the first would look like a
// mismatch and get wrongly rejected. Confirmed 2026-09-11.
$poolSoFar = $po_id > 0 ? tpCourierPoolTotalForPo($db_conn, $po_id) : tpCourierPoolTotal($db_conn, $tp_id, $productType);
$remainingAmount = max(0, round($requiredAmount - $poolSoFar, 2));

$file = $_FILES['screenshot'] ?? null;
if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
    respond(['success' => false, 'message' => 'No file received.'], 400);
}
if ($file['error'] !== UPLOAD_ERR_OK) {
    respond(['success' => false, 'message' => 'Upload failed. Please try again.'], 400);
}
if ($file['size'] > 10 * 1024 * 1024) {
    respond(['success' => false, 'message' => 'Image is too large. Maximum allowed size is 10 MB.'], 400);
}

$isImage = @getimagesize($file['tmp_name']) !== false;
$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$isUnconvertedHeic = !$isImage && in_array($ext, ['heic', 'heif'], true);

if (!$isImage && !$isUnconvertedHeic) {
    respond(['success' => false, 'message' => 'File must be a valid image (JPG/PNG/WEBP/GIF/HEIC).'], 400);
}

// Same exact image bytes reused by anyone — the same TP re-uploading, or a
// different TP submitting someone else's proof — can't fund a second
// courier payment. Hashed from the raw uploaded bytes (before compression),
// so a re-compressed copy of the identical screenshot still matches.
$imageHash = hash_file('sha256', $file['tmp_name']);
if ($imageHash && tpCourierImageIsDuplicate($db_conn, $imageHash)) {
    respond(['success' => false, 'message' => 'This exact screenshot has already been uploaded (it is either pending review or already accepted) — it cannot be reused for another payment.'], 400);
}

$uploadDir = __DIR__ . '/courier_payment_screenshots/';
if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

// A retry upload (po_id > 0, an already-submitted order whose earlier
// courier payment was rejected) links straight to that PO on insert, rather
// than joining the pre-submission po_id-IS-NULL pool — it's already known
// which order this screenshot is for.
$poIdForInsert = $po_id > 0 ? $po_id : null;

// Company-approved, not-yet-used "No Transaction ID" exception for this
// exact (TP, product_type, po_id) scope — if present, the missing-reference
// check further down waives instead of rejecting outright. 2026-11-28.
tpEnsureCourierNoTxnIdRequestTable($db_conn);
$noTxnIdWaiver = tpCourierNoTxnIdRequestGetActiveApproved($db_conn, $tp_id, $productType, $poIdForInsert);
$waiveTransactionId = $noTxnIdWaiver !== null;

if ($isUnconvertedHeic) {
    $screenshotName = 'cpay_' . $tp_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.heic';
    if (!safe_move_uploaded_file($file['tmp_name'], $uploadDir . $screenshotName)) {
        respond(['success' => false, 'message' => 'Could not save the uploaded file. Please try again.'], 500);
    }
    $reason = 'HEIC image could not be automatically verified — needs manual review.';
    $stmt = $db_conn->prepare(
        "INSERT INTO tp_courier_payments (territory_partner_id, product_type, total_boxes, total_covers, required_amount, file_path, image_hash, po_id, status, rejection_reason)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending_review', ?)"
    );
    $stmt->bind_param('isiidssis', $tp_id, $productType, $totalBoxes, $totalCovers, $requiredAmount, $screenshotName, $imageHash, $poIdForInsert, $reason);
    $stmt->execute();
    $id = $db_conn->insert_id;
    $stmt->close();
    respond(['success' => true, 'screenshot' => ['id' => $id, 'status' => 'pending_review', 'reason' => $reason]]);
}

// Claude-vision-first, OCR-fallback — same two engines as the advance-
// payment/PO-excess flow, but the recipient check here verifies against
// whatever UPI ID is CURRENTLY configured on the settings page ($expectedUpi),
// not a hardcoded "Femi9" name list — the courier-collection account is
// usually a personal name (e.g. "Jayadeepa R"), so the generic name check
// used to wrongly reject genuinely correct payments. Confirmed 2026-09-04.
$classification = null;
try {
    $vision = new ClaudeVisionService();
    $visionResult = $vision->analyzeScreenshot($file['tmp_name'], [], $expectedUpi, $expectedPayeeName, $expectedPayeeNameAlt);
    if ($visionResult['success']) {
        $classification = classifyCourierVisionResult($visionResult, $remainingAmount, $expectedUpi, $expectedPayeeName, $waiveTransactionId, $expectedPayeeNameAlt);
    }
} catch (\Throwable $e) {
    // Falls through to OCR fallback.
}

if ($classification === null) {
    $ocrText = '';
    $ocrAvailable = true;
    try {
        $ocr = new OcrService();
        $ocrResult = $ocr->extractText($file['tmp_name']);
        $ocrText = $ocrResult['success'] ? $ocrResult['text'] : '';
        $ocrAvailable = $ocrResult['success'];
    } catch (\Throwable $e) {
        $ocrAvailable = false;
    }

    if ($ocrAvailable) {
        $classification = courierClassifyFromOcr(PaymentScreenshotParser::classify($ocrText), $remainingAmount, $expectedUpi, $expectedPayeeName, $waiveTransactionId, $expectedPayeeNameAlt);
    } else {
        $classification = [
            'status' => 'pending_review',
            'amount' => null,
            'reference' => null,
            'payment_date' => null,
            'reason' => 'Automatic verification is temporarily unavailable — this screenshot will be reviewed manually.',
            'raw_text' => '',
        ];
    }
}

// PaymentScreenshotParser::classify() is shared with the advance-payment/PO
// flow and always applies its own hardcoded "Femi9 name" recipient gate —
// courier payment re-judges on amount AND on whether $expectedUpi's exact
// UPI ID text appears anywhere in the raw OCR text instead (OCR has no
// structured recipient field to compare directly, unlike Claude vision). A
// genuinely signal-free image (no amount, no UTR, no payment keyword
// anywhere) is still rejected outright; a readable payment whose UPI ID text
// can't be confirmed goes to pending_review for a human, never an outright
// reject — the ID might just be rendered in a way plain OCR can't isolate.
// OCR has no structured date field (unlike Claude vision), so payment_date
// is always null here — the same-day check only actually enforces on the
// Claude vision path, which is the primary engine; this fallback only runs
// when Claude's API is unavailable.
function courierTextLooksLikeFailure(string $text): bool {
    $lower = strtolower($text);
    foreach (TP_COURIER_FAILURE_PHRASES as $phrase) {
        if (strpos($lower, $phrase) !== false) return true;
    }
    return false;
}

function courierClassifyFromOcr(array $ocrResult, float $remainingAmount, ?string $expectedUpi, ?string $expectedPayeeName = null, bool $waiveTransactionId = false, ?string $expectedPayeeNameAlt = null): array {
    if ($ocrResult['status'] === 'rejected'
        && strpos($ocrResult['reason'] ?? '', "doesn't look like a payment screenshot") !== false) {
        return $ocrResult + ['payment_date' => null];
    }
    if (courierTextLooksLikeFailure($ocrResult['raw_text'] ?? '')) {
        return ['status' => 'rejected', 'amount' => $ocrResult['amount'], 'reference' => $ocrResult['reference'], 'payment_date' => null,
            'reason' => 'This screenshot shows a failed or incomplete payment (the money was not actually debited) — please upload a screenshot of a successful, completed payment.',
            'raw_text' => $ocrResult['raw_text']];
    }
    if ($ocrResult['amount'] === null) {
        return ['status' => 'pending_review', 'amount' => null, 'reference' => $ocrResult['reference'], 'payment_date' => null,
            'reason' => 'Could not clearly read the paid amount from this screenshot.', 'raw_text' => $ocrResult['raw_text']];
    }
    // A TP can split the courier payment across up to 5 screenshots — this
    // one only needs to NOT exceed what's still owed (a rupee of slack for
    // OCR rounding), not match the full amount exactly. Underpaying is fine;
    // the remaining balance just waits for another screenshot.
    if ((float)$ocrResult['amount'] - $remainingAmount > 1.0) {
        return ['status' => 'rejected', 'amount' => $ocrResult['amount'], 'reference' => $ocrResult['reference'], 'payment_date' => null,
            'reason' => 'The amount in this screenshot (₹' . number_format((float)$ocrResult['amount'], 2) . ') is more than what\'s still owed (₹' . number_format($remainingAmount, 2) . ').',
            'raw_text' => $ocrResult['raw_text']];
    }
    // OCR text has no structured recipient field, so plain-text search is the
    // only tool here — matched against EITHER the UPI ID or the configured
    // payee name (a short first-name fragment is enough, e.g. "Uma").
    $recipientTextMatches = $expectedUpi !== null && stripos($ocrResult['raw_text'], $expectedUpi) !== false;
    if (!$recipientTextMatches) {
        // Whole-word match against the raw text — a raw substring search
        // would treat "Uma" as found inside an unrelated word like "Kumar"
        // ("K-uma-r") and wrongly accept a different person's payment.
        // Checked against EITHER configured payee name.
        foreach ([$expectedPayeeName, $expectedPayeeNameAlt] as $nameOption) {
            if ($nameOption === null) { continue; }
            $firstName = trim(explode(' ', $nameOption)[0] ?? '');
            if ($firstName !== '' && preg_match('/(?<![A-Za-z])' . preg_quote($firstName, '/') . '(?![A-Za-z])/i', $ocrResult['raw_text'])) {
                $recipientTextMatches = true;
                break;
            }
        }
    }
    if ($expectedUpi !== null && !$recipientTextMatches) {
        // This is the ONLY safety net when Claude Vision is unavailable (e.g.
        // ANTHROPIC_API_KEY unconfigured, or the API is down) — without it,
        // a screenshot clearly paid to a completely different person (Google
        // Pay/PhonePe success screens almost always print "To <NAME>" in
        // plain readable text) would silently sit as pending_review and
        // still count toward the courier payment pool, letting the order go
        // through unpaid. A confidently-extracted "To <name>" that clearly
        // isn't the expected payee is rejected outright, same posture as the
        // Claude Vision path; if no such name can be confidently pulled out
        // of the noisy OCR text, this stays the safer pending_review.
        // Confirmed 2026-09-23.
        $extractedName = null;
        if (preg_match('/\bTo:?\s+([A-Za-z][A-Za-z.\' ]{2,40}?)(?=\s*(?:\r?\n|₹|Rs\.?\s?\d|UPI|Bank|\d|$))/', $ocrResult['raw_text'], $m)) {
            $extractedName = trim($m[1]);
        }
        if ($extractedName !== null && mb_strlen($extractedName) >= 3) {
            // Whole-WORD comparison, not raw substring containment — "Uma" is
            // a literal substring of "Kumar" ("K-uma-r"), so a naive
            // stripos() would wrongly accept a totally different person
            // whose name just happens to contain those letters. Confirmed
            // 2026-09-23.
            $nameMatches = false;
            $extractedWords = preg_split('/[^A-Za-z]+/', $extractedName, -1, PREG_SPLIT_NO_EMPTY);
            foreach ([$expectedPayeeName, $expectedPayeeNameAlt] as $nameOption) {
                if ($nameOption === null) { continue; }
                foreach (preg_split('/\s+/', $nameOption) as $part) {
                    if (mb_strlen($part) < 3) { continue; }
                    foreach ($extractedWords as $word) {
                        if (strcasecmp($word, $part) === 0) { $nameMatches = true; break 3; }
                    }
                }
            }
            if (!$nameMatches) {
                $displayNames = implode(' / ', array_filter([$expectedPayeeName, $expectedPayeeNameAlt]));
                return ['status' => 'rejected', 'amount' => $ocrResult['amount'], 'reference' => $ocrResult['reference'], 'payment_date' => null,
                    'reason' => 'This payment was made to "' . $extractedName . '", not the courier collection account'
                        . ($displayNames !== '' ? ' (' . $displayNames . ')' : '') . '. Please pay to '
                        . ($displayNames !== '' ? $displayNames : $expectedUpi) . ' (' . $expectedUpi . ') and upload that screenshot.',
                    'raw_text' => $ocrResult['raw_text']];
            }
        }
        return ['status' => 'pending_review', 'amount' => $ocrResult['amount'], 'reference' => $ocrResult['reference'], 'payment_date' => null,
            'reason' => 'Could not confirm the payment was made to ' . $expectedUpi . ' — needs manual review.',
            'raw_text' => $ocrResult['raw_text']];
    }
    // Same transaction/reference ID requirement as the Claude Vision path
    // (classifyCourierVisionResult) — no ID means outright reject, per
    // confirmed business decision: a screenshot without a visible
    // transaction ID is not acceptable proof of payment at all. Waived when
    // Company has approved a "No Transaction ID" exception for this exact
    // TP/order (2026-11-28) — 'used_no_txnid_waiver' tells the caller to
    // consume that one-time exception now that it's actually been used.
    if (empty($ocrResult['reference'])) {
        if ($waiveTransactionId) {
            return ['status' => 'pending_review', 'amount' => $ocrResult['amount'], 'reference' => null, 'payment_date' => null,
                'reason' => 'No Transaction ID shown — allowed under your approved exception. Awaiting manual confirmation.',
                'raw_text' => $ocrResult['raw_text'], 'used_no_txnid_waiver' => true];
        }
        return ['status' => 'rejected', 'amount' => $ocrResult['amount'], 'reference' => null, 'payment_date' => null,
            'reason' => 'This screenshot does not show a transaction ID. Please upload a screenshot that clearly shows the transaction/reference ID.',
            'raw_text' => $ocrResult['raw_text']];
    }
    // Store the screenshot's OWN detected amount (not the full required
    // amount) — the pool functions (tpCourierPoolTotal/tpCourierPoolTotalForPo)
    // sum every accepted/pending_review screenshot's amount to track partial
    // payments, so overwriting this with the full total would double-count.
    //
    // No more auto-accept here, even when amount/recipient/reference all
    // check out — Company or Track must explicitly click Accept before this
    // counts as a confirmed payment (2026-11-28, user-requested: "automatic
    // ah accept agurathu venam, pending la irukanum, company accept
    // pannanum illana track on accept pannuvanga"). Their existing Accept
    // actions (track/received-action-ajax.php, company/courier-payment-
    // review-action-ajax.php) already only act on pending_review rows, so
    // this alone routes every screenshot through that same manual review.
    return ['status' => 'pending_review', 'amount' => $ocrResult['amount'], 'reference' => $ocrResult['reference'], 'payment_date' => null,
        'reason' => 'Payment details verified automatically — awaiting final confirmation.', 'raw_text' => $ocrResult['raw_text']];
}

// Requires the amount to match AND (when a UPI ID is configured) the
// recipient to match that exact UPI ID or the configured payee name. A
// mismatch is split into two cases: if the screenshot clearly shows SOME
// other identifiable recipient (a readable name/UPI text that just isn't
// the expected one — e.g. paid to a random friend), it's an outright
// reject, since a pending_review here would still count toward the
// courier-payment pool and let the PO submit as if it had been paid,
// before any human ever looks at it. Only a genuinely illegible/unclear
// recipient (nothing readable to compare at all) downgrades to
// pending_review, reviewed on the company's Courier Payment column
// (tp-today-orders.php). Confirmed 2026-09-22.
function classifyCourierVisionResult(array $v, float $remainingAmount, ?string $expectedUpi, ?string $expectedPayeeName = null, bool $waiveTransactionId = false, ?string $expectedPayeeNameAlt = null): array {
    $raw = 'Claude vision: amount=' . ($v['amount'] ?? 'null') . ' reference=' . ($v['reference'] ?? 'null')
        . ' payment_date=' . ($v['payment_date'] ?? 'null') . ' confidence=' . $v['confidence']
        . ' looks_like_payment_screenshot=' . ($v['looks_like_payment_screenshot'] ? 'true' : 'false')
        . ' payment_succeeded=' . (($v['payment_succeeded'] ?? true) ? 'true' : 'false')
        . ($v['reasoning'] ? (' — ' . $v['reasoning']) : '');
    $paymentDate = $v['payment_date'] ?? null;

    if (!$v['looks_like_payment_screenshot']) {
        return ['status' => 'rejected', 'amount' => null, 'reference' => null, 'payment_date' => null,
            'reason' => "This doesn't look like a payment screenshot — please upload a screenshot of the actual payment confirmation (UPI success screen, bank transfer receipt, etc.).",
            'raw_text' => $raw];
    }
    // A FAILED/incomplete transaction screen is never valid proof, no matter
    // what amount/recipient text also appears on it (e.g. a bank-limit error
    // still shows the intended amount and payee — the money never moved).
    // Checked before amount/recipient so a failure screen can't slip through
    // just because its numbers happen to look right.
    if (!($v['payment_succeeded'] ?? true)) {
        return ['status' => 'rejected', 'amount' => $v['amount'], 'reference' => $v['reference'], 'payment_date' => $paymentDate,
            'reason' => 'This screenshot shows a failed or incomplete payment (the money was not actually debited) — please upload a screenshot of a successful, completed payment.',
            'raw_text' => $raw];
    }
    if ($v['amount'] === null) {
        return ['status' => 'pending_review', 'amount' => null, 'reference' => $v['reference'], 'payment_date' => $paymentDate,
            'reason' => 'Could not clearly read the paid amount from this screenshot.', 'raw_text' => $raw];
    }
    // A TP can split the courier payment across up to 5 screenshots — this
    // one only needs to NOT exceed what's still owed (a rupee of slack for
    // vision reading a paisa off), not match the full amount exactly.
    // Underpaying is fine; the remaining balance just waits for another
    // screenshot. Confirmed 2026-09-11.
    if ((float)$v['amount'] - $remainingAmount > 1.0) {
        return ['status' => 'rejected', 'amount' => $v['amount'], 'reference' => $v['reference'], 'payment_date' => $paymentDate,
            'reason' => 'The amount in this screenshot (₹' . number_format((float)$v['amount'], 2) . ') is more than what\'s still owed (₹' . number_format($remainingAmount, 2) . ').',
            'raw_text' => $raw];
    }
    if ($expectedUpi !== null && !$v['recipient_matches']) {
        $identified = trim((string)($v['recipient_identified_as'] ?? ''));
        $displayNames = implode(' / ', array_filter([$expectedPayeeName, $expectedPayeeNameAlt]));
        if ($identified !== '') {
            // A clearly different, identifiable recipient — not the courier
            // collection account. Outright reject: a pending_review here
            // would still count toward the payment pool and let the order
            // go through unpaid until a human eventually catches it.
            return ['status' => 'rejected', 'amount' => $v['amount'], 'reference' => $v['reference'], 'payment_date' => $paymentDate,
                'reason' => 'This payment was made to "' . $identified . '", not the courier collection account'
                    . ($displayNames !== '' ? ' (' . $displayNames . ')' : '') . '. Please pay to '
                    . ($displayNames !== '' ? $displayNames : $expectedUpi) . ' (' . $expectedUpi . ') and upload that screenshot.',
                'raw_text' => $raw];
        }
        return ['status' => 'pending_review', 'amount' => $v['amount'], 'reference' => $v['reference'], 'payment_date' => $paymentDate,
            'reason' => 'Could not confirm the payment was made to ' . $expectedUpi . ' — needs manual review.',
            'raw_text' => $raw];
    }
    // A transaction/reference ID (UTR, UPI ref, etc.) is required proof this
    // is a real, traceable payment — without it there's nothing to look up
    // or dedupe against later, so this can't auto-accept even if the amount
    // and recipient otherwise look right. Outright rejected, per confirmed
    // business decision: a screenshot without a visible transaction ID is
    // not acceptable proof of payment at all.
    if (empty($v['reference'])) {
        if ($waiveTransactionId) {
            return ['status' => 'pending_review', 'amount' => $v['amount'], 'reference' => null, 'payment_date' => $paymentDate,
                'reason' => 'No Transaction ID shown — allowed under your approved exception. Awaiting manual confirmation.',
                'raw_text' => $raw, 'used_no_txnid_waiver' => true];
        }
        return ['status' => 'rejected', 'amount' => $v['amount'], 'reference' => null, 'payment_date' => $paymentDate,
            'reason' => 'This screenshot does not show a transaction ID. Please upload a screenshot that clearly shows the transaction/reference ID.',
            'raw_text' => $raw];
    }
    // Store the screenshot's OWN detected amount (not the full required
    // amount) — the pool functions (tpCourierPoolTotal/tpCourierPoolTotalForPo)
    // sum every accepted/pending_review screenshot's amount to track partial
    // payments, so overwriting this with the full total would double-count.
    //
    // No more auto-accept here, even when amount/recipient/reference all
    // check out — same 2026-11-28 user-requested change as the OCR fallback
    // path above (see its own comment for the full reasoning).
    return ['status' => 'pending_review', 'amount' => $v['amount'], 'reference' => $v['reference'], 'payment_date' => $paymentDate,
        'reason' => 'Payment details verified automatically — awaiting final confirmation.', 'raw_text' => $raw];
}

// A reference already used to fund an accepted advance-payment or PO-excess
// screenshot can't also fund a courier payment — same cross-purpose dedup
// posture as advancePaymentSubmissionReferenceIsDuplicate(). Checked for
// 'pending_review' too (not just 'accepted') now that a verified screenshot
// never auto-accepts — a reused reference is grounds for outright rejection
// regardless of whether this screenshot would otherwise have sailed through
// or waited for manual review (2026-11-28).
if (in_array($classification['status'], ['accepted', 'pending_review'], true) && $classification['reference']
    && (poScreenshotReferenceIsDuplicate($db_conn, $classification['reference'])
        || courierPaymentReferenceIsDuplicate($db_conn, $classification['reference']))) {
    $classification['status'] = 'rejected';
    $classification['reason'] = 'This payment reference has already been used on another payment.';
}

function courierPaymentReferenceIsDuplicate($db_conn, string $referenceNumber): bool {
    $referenceNumber = trim($referenceNumber);
    if ($referenceNumber === '') return false;
    $stmt = $db_conn->prepare(
        "SELECT COUNT(*) AS cnt FROM tp_courier_payments WHERE status IN ('accepted', 'pending_review') AND UPPER(TRIM(reference_number)) = UPPER(TRIM(?))"
    );
    $stmt->bind_param('s', $referenceNumber);
    $stmt->execute();
    $cnt = (int)($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $stmt->close();
    return $cnt > 0;
}

$screenshotName = 'cpay_' . $tp_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.jpg';
if (!compressPoScreenshot($file['tmp_name'], $uploadDir . $screenshotName)) {
    respond(['success' => false, 'message' => 'File must be a valid image (JPG/PNG/WEBP/GIF).'], 400);
}

$reason = $classification['status'] === 'accepted' ? null : $classification['reason'];

$stmt = $db_conn->prepare(
    "INSERT INTO tp_courier_payments
        (territory_partner_id, product_type, total_boxes, total_covers, required_amount, detected_amount, reference_number, ocr_raw_text, image_hash, payment_date, file_path, po_id, status, rejection_reason)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);
$detectedAmount = $classification['amount'];
$paymentDateToStore = $classification['payment_date'] ?? null;
$stmt->bind_param(
    'isiiddsssssiss',
    $tp_id, $productType, $totalBoxes, $totalCovers, $requiredAmount,
    $detectedAmount, $classification['reference'], $classification['raw_text'],
    $imageHash, $paymentDateToStore, $screenshotName, $poIdForInsert, $classification['status'], $reason
);
$stmt->execute();
$id = $db_conn->insert_id;
$stmt->close();

// Consume the one-time "No Transaction ID" exception now that it actually
// let this screenshot through without a reference — it can't be reused for
// the next payment. 2026-11-28.
if (!empty($classification['used_no_txnid_waiver']) && $noTxnIdWaiver) {
    tpCourierNoTxnIdRequestMarkApplied($db_conn, (int)$noTxnIdWaiver['id']);
}

respond([
    'success' => true,
    'screenshot' => [
        'id' => $id,
        'status' => $classification['status'],
        'detected_amount' => $classification['amount'],
        'reason' => $reason,
    ],
]);

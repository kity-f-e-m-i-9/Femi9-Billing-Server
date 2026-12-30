<?php
// Public endpoint — 17Track itself POSTs here directly over the internet
// whenever a registered number's status changes (configured at
// admin.17track.net -> Settings -> Webhook), so there is no Track-portal
// login session to check here; this file deliberately skips
// checksession.php/config.php (session + CSRF guarded, meant for logged-in
// browser requests only) and wires up just the DB connection itself.
//
// Rather than trust the webhook's own numeric status code (whose exact
// enum isn't confirmed to match the string statuses GetTrackInfo v2.2
// returns, which is what the rest of this feature is built around), this
// re-fetches the authoritative current status via the same
// Track17Service::checkTracking() path the "Check Status" button already
// uses — the webhook POST is treated purely as a "go recheck this number
// now" trigger, not as the status source itself.
require_once __DIR__ . '/include/db-connect.php';
require_once __DIR__ . '/include/InvoiceTracking.php';
require_once __DIR__ . '/../shared/Track17Service.php';

header('Content-Type: application/json');
error_reporting(0);

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);

$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
@file_put_contents($logDir . '/track17-webhook.log', '[' . date('Y-m-d H:i:s') . "] RECEIVED: $raw\n", FILE_APPEND);

function track17WebhookRespond($ok, $message) {
    http_response_code(200); // Always 200 so 17Track doesn't retry a payload we understood but chose not to act on.
    echo json_encode(['ok' => $ok, 'message' => $message]);
    exit;
}

if (!is_array($payload) || !isset($payload['data'])) {
    track17WebhookRespond(false, 'Invalid payload');
}

// Two accepted ways in: (A) a trusted relay carrying our own shared secret
// in a header, since 17Track's own account-level webhook slot is already
// used by another system (Lumi9) and that system's own handler re-POSTs
// (relays) the data to us instead — a relayed request may not preserve
// 17Track's exact raw JSON bytes, so the strict signature check below can't
// be required of it; or (B) 17Track calling this URL directly in the
// future, verified the normal way.
$relayKey = $_ENV['TRACK17_WEBHOOK_RELAY_KEY'] ?? '';
$givenRelayKey = $_SERVER['HTTP_X_WEBHOOK_RELAY_KEY'] ?? '';
$relayOk = $relayKey !== '' && $givenRelayKey !== '' && hash_equals($relayKey, $givenRelayKey);

if (!$relayOk) {
    // Signature check per 17Track's docs: sha256("<event>/<data-json>/<secret>")
    // must equal the payload's own "sign". The secret is assumed to be the
    // same access key used as the 17token header elsewhere in this app
    // (TRACK17_API_KEY) — if 17Track actually uses a separate webhook-specific
    // secret, every request will fail this check and get logged below with
    // both hashes, which is exactly the evidence needed to fix the assumption
    // once a real webhook delivery is seen.
    $secret = $_ENV['TRACK17_API_KEY'] ?? '';
    $dataRaw = json_encode($payload['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $expectedSign = hash('sha256', ($payload['event'] ?? '') . '/' . $dataRaw . '/' . $secret);
    $givenSign = $payload['sign'] ?? '';
    $signOk = $givenSign !== '' && hash_equals($expectedSign, $givenSign);

    if (!$signOk) {
        @file_put_contents(
            $logDir . '/track17-webhook.log',
            '[' . date('Y-m-d H:i:s') . "] SIGNATURE MISMATCH (and no valid relay key) expected=$expectedSign given=$givenSign\n",
            FILE_APPEND
        );
        track17WebhookRespond(false, 'Signature mismatch');
    }
}

$number = trim($payload['data']['number'] ?? '');
if ($number === '') {
    track17WebhookRespond(false, 'No tracking number in payload');
}

$stmt = $db_conn->prepare("
    SELECT tp_invoice_id, courier_name, carrier_code, carrier_param
    FROM tp_invoice_tracking
    WHERE tracking_number = ?
    ORDER BY id DESC
    LIMIT 1
");
$stmt->bind_param('s', $number);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    track17WebhookRespond(false, 'No invoice found for this tracking number');
}

try {
    $service = new Track17Service();
    $result = $service->checkTracking(
        $number,
        $row['courier_name'] ?: null,
        $row['carrier_code'] !== null ? (int)$row['carrier_code'] : null,
        null,
        $row['carrier_param'] ?: null
    );
} catch (\Throwable $e) {
    $result = ['success' => false, 'message' => $e->getMessage()];
}

if ($result['success']) {
    recordTrackingCheckResult($db_conn, (int)$row['tp_invoice_id'], $result['status'] ?? null, $result['status_label'] ?? null);
    @file_put_contents(
        $logDir . '/track17-webhook.log',
        '[' . date('Y-m-d H:i:s') . "] UPDATED tp_invoice_id={$row['tp_invoice_id']} number=$number status=" . ($result['status'] ?? 'null') . "\n",
        FILE_APPEND
    );
    track17WebhookRespond(true, 'Updated');
}

@file_put_contents(
    $logDir . '/track17-webhook.log',
    '[' . date('Y-m-d H:i:s') . "] RECHECK FAILED number=$number message=" . ($result['message'] ?? '') . "\n",
    FILE_APPEND
);
track17WebhookRespond(false, 'Recheck failed: ' . ($result['message'] ?? ''));

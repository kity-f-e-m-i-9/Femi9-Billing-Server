<?php
/**
 * Temporary switch to stop Territory Partners MAKING new Purchase Orders.
 * Their existing orders (My Purchase Orders, courier payment, delete) stay open.
 *
 * CLOSED by default since 30-11-2026. To re-open everywhere, set
 * TP_PURCHASE_ORDER_CLOSED to false and deploy. A TP_BLOCK_PURCHASE_ORDER
 * line in shared/.env (never deployed) overrides it on that one machine:
 * 1 closes, 0 opens.
 */
const TP_PURCHASE_ORDER_CLOSED = true;

function tpPurchaseOrderBlocked(): bool
{
    $value = $_ENV['TP_BLOCK_PURCHASE_ORDER'] ?? getenv('TP_BLOCK_PURCHASE_ORDER');
    if ($value === false) {
        return TP_PURCHASE_ORDER_CLOSED;
    }
    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
}

/**
 * Stops the request if it is a step of making a new Purchase Order while
 * the switch is on. Called from checksession.php, after the login checks.
 */
function tpEnforcePurchaseOrderBlock(): void
{
    $pages     = ['add-purchase-order.php'];
    $endpoints = ['purchase-order-action.php', 'stash-po-draft.php',
                  'upload-po-screenshot.php', 'remove-po-screenshot.php'];

    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $isPage = in_array($script, $pages, true);
    if (!($isPage || in_array($script, $endpoints, true)) || !tpPurchaseOrderBlocked()) {
        return;
    }

    $message = 'Making new Purchase Orders is temporarily unavailable. Please try again later.';
    http_response_code(403);

    if (!$isPage) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => $message, 'message' => $message]);
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>Purchase Order unavailable</title></head>'
       . '<body style="font-family:system-ui,sans-serif;text-align:center;padding:60px 20px;">'
       . '<h2>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</h2>'
       . '<p><a href="manage-purchase-orders.php">My Purchase Orders</a> &nbsp;|&nbsp; <a href="dashboard.php">Dashboard</a></p></body></html>';
    exit;
}

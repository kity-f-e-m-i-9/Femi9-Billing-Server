<?php
/**
 * Temporary switch to stop Territory Partners MAKING new Purchase Orders.
 * Their existing orders (My Purchase Orders, courier payment, delete) stay open.
 *
 * Off unless shared/.env has TP_BLOCK_PURCHASE_ORDER=1 — .env is never
 * deployed, so this only affects the machine whose .env turns it on. To
 * re-open, remove that line (or set it to 0).
 */
function tpPurchaseOrderBlocked(): bool
{
    $value = $_ENV['TP_BLOCK_PURCHASE_ORDER'] ?? getenv('TP_BLOCK_PURCHASE_ORDER');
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

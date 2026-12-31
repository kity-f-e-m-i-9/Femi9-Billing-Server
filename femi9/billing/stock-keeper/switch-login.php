<?php
// Consumes a portal_login_bridge token minted by stock-keeper/CheckLogin.php
// after a successful login. Standalone portal, no cross-portal bridge or
// dual-account logic otherwise — same reason as track/switch-login.php.
$_hadExistingSession = isset($_COOKIE[session_name() ?: 'PHPSESSID']);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/include/db-connect.php';
require_once __DIR__ . '/../shared/session-bridge.php';

$token = $_GET['token'] ?? '';
$payload = $token ? consumeBridgeToken($db_conn, $token) : null;

if (!$payload || ($payload['type'] ?? '') !== 'stock_keeper') {
    header('Location: index.php?sessionexpiry');
    exit;
}

if ($_hadExistingSession) {
    session_regenerate_id(true);
}
$_SESSION['LOGIN_USER']      = $payload['mobile'];
$_SESSION['LOGIN_USER_ID']   = $payload['id'];
$_SESSION['LOGIN_USER_NAME'] = $payload['name'];
$_SESSION['LOGIN_USER_TYPE'] = $payload['type'];
$_SESSION['last_activity']   = time();

header('Location: dashboard.php');
exit;

<?php require_once __DIR__ . '/../shared/csrf-guard.php'; femi_csrf_guard();
// Standalone login portal, same pattern as track/checksession.php — no
// cross-portal bridge/dual-account logic, never linked to any other login.
ini_set('session.gc_maxlifetime', 18000); // match 5-hour app timeout; php.ini default (24min) was killing idle sessions
if (session_status() === PHP_SESSION_NONE) {
    if (!is_dir(session_save_path()) || !is_writable(session_save_path())) {
        session_save_path(sys_get_temp_dir());
    }
    session_start();
}

require_once __DIR__ . '/include/db-connect.php';
require_once __DIR__ . '/../shared/user-config.php';
require_once __DIR__ . '/include/StockKeeperDb.php';
ensureStockKeeperUsersTable($db_conn);
ensureStockKeeperStockTables($db_conn);

if (!isset($_SESSION['LOGIN_USER']) || $_SESSION['LOGIN_USER'] === '' || ($_SESSION['LOGIN_USER_TYPE'] ?? '') !== 'stock_keeper') {
    $_SESSION['errorMessage'] = 'Session Expired. Please login again.';
    header('Location: index.php?sessionexpiry');
    exit;
}

$timeout_duration = 18000; // 5 hours
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['errorMessage'] = 'Session expired due to inactivity. Please login again.';
    header('Location: index.php?sessionexpiry');
    exit;
}
$_SESSION['last_activity'] = time();

$log_username = $_SESSION['LOGIN_USER'];
$Login_user_IDvl = $_SESSION['LOGIN_USER_ID'] ?? '';
$Login_user_TYPEvl = $_SESSION['LOGIN_USER_TYPE'] ?? 'stock_keeper';

$stmt_LoGuserDtails = $db_conn->prepare("SELECT * FROM stock_keeper_users WHERE mobile = ? LIMIT 1");
$stmt_LoGuserDtails->bind_param('s', $log_username);
$stmt_LoGuserDtails->execute();
$result_LoGuserDtails = $stmt_LoGuserDtails->get_result()->fetch_assoc();
$stmt_LoGuserDtails->close();

if (!$result_LoGuserDtails) {
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['errorMessage'] = 'User account not found. Please contact support.';
    header('Location: index.php');
    exit;
}

if (($result_LoGuserDtails['account_status'] ?? '') !== 'active') {
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['errorMessage'] = 'Your account has been deactivated. Please contact support.';
    header('Location: index.php');
    exit;
}

if (!isset($_SESSION['LOGIN_USER_ID'])) {
    $_SESSION['LOGIN_USER_ID'] = $result_LoGuserDtails['id'];
}
if (!isset($_SESSION['LOGIN_USER_NAME'])) {
    $_SESSION['LOGIN_USER_NAME'] = $result_LoGuserDtails['name'];
}
?>

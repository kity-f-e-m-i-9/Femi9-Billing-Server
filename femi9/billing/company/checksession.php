<?php require_once __DIR__ . '/../shared/csrf-guard.php'; femi_csrf_guard();
// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    // match 5-hour app timeout; php.ini default (24min) was killing idle sessions.
    // Must run before session_start() — several AJAX endpoints call session_start()
    // themselves before include()-ing this file, and ini_set() for a session.*
    // directive throws a warning (and is a no-op) once a session is already active.
    ini_set('session.gc_maxlifetime', 18000);
    if (!is_dir(session_save_path()) || !is_writable(session_save_path())) {
        session_save_path(sys_get_temp_dir());
    }
    // Set explicitly in code, not just via .htaccess/.user.ini's php_value
    // session.name — confirmed on production (2026-10-26) that this portal
    // and territory-partner/ were BOTH silently falling back to the same
    // default PHPSESSID cookie there (the ini directive wasn't taking
    // effect under that host's PHP handler), so "Login as TP" from here
    // was overwriting this very company session's data in place: the admin
    // got bounced to "User account not found" on their next company page,
    // because checksession.php then found the TP's mobile number sitting in
    // LOGIN_USER instead of the admin's username. Calling session_name()
    // here guarantees the cookie name regardless of whether the host honors
    // those ini files.
    session_name('femi9_company_sess');
    session_start();
}

// Include database connection
require_once __DIR__ . '/include/db-connect.php';

// Sales BDM access to a narrow allowlist of Territory Partner pages —
// verified via a DB-backed bridge token (see salesbdm/CheckLogin.php), not
// a mirrored PHP session, since PHP session portability across the
// salesbdm/ vs company/ session stores (different session.name per
// company/.htaccess) isn't guaranteed across hosting environments. Looked
// up fresh on every request — no dependency on $_SESSION at all for this
// path, so it runs before the normal company-staff login check below,
// which would otherwise reject a BDM outright (they aren't in admin_log).
$_bdmAllowedScripts = [
    'add-territory-partner.php', 'manage-territory-partner.php', 'edit-territory-partner.php',
    'territory-partner-action.php', 'delete-territory-partner.php', 'toggle-partner-status.php',
    'get-tp-flat-nodes.php', 'search-referral-user.php', 'login-as-tp.php',
    'toggle-tp-pickup.php', 'toggle-tp-pickup-bulk.php',
    'add-channel-partner.php', 'manage-channel-partner.php', 'edit-channel-partner.php',
    'channel-partner-action.php', 'delete-channel-partner.php', 'cp-stock.php', 'get-cp-flat-nodes.php',
    'manage-field-orders.php', 'field-orders-summary.php',
    'bdm-ms-shop-view.php', 'ms-team-shops.php', 'ms_prorders.php', 'export-ms-team-shops.php',
];
// A real, already-logged-in company session (e.g. a dual-role BDM who used
// "Switch to Company Login") must always win over this narrow bridge — the
// femi9_bdm_bridge cookie is path=/ and outlives the switch, so without this
// guard it would keep silently downgrading a full company session back to
// the BDM's own narrow TP scope on every one of these pages.
//
// Checked via LOGIN_USER_TYPE === 'company' specifically (set only by a
// real company login — CheckLogin.php / switch-login.php), NOT just
// whether LOGIN_USER is non-empty: the bridge branch below sets
// $_SESSION['LOGIN_USER'] itself as a side effect (so app-header.php can
// read the BDM's name), so checking LOGIN_USER alone made the bridge
// disable itself on every request after its own first one in the same
// browser session — a single-role BDM (no company account at all) would
// load the first bridged page fine, then get logged out / see "Failed to
// load" on every link/AJAX call after that.
$_hasRealCompanySession = !empty($_SESSION['LOGIN_USER']) && ($_SESSION['LOGIN_USER_TYPE'] ?? '') === 'company';
if (!empty($_COOKIE['femi9_bdm_bridge']) && !$_hasRealCompanySession && in_array(basename($_SERVER['SCRIPT_NAME']), $_bdmAllowedScripts, true)) {
    $db_conn->query("CREATE TABLE IF NOT EXISTS salesbdm_company_bridge (
        token VARCHAR(64) PRIMARY KEY,
        bdm_id INT NOT NULL,
        expires_at TIMESTAMP NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    // sales_bdm_staff.zone may not exist yet on every environment (self-migrated
    // lazily by company/salesbdm-team-report.php) — guard here too so this bridge
    // query never 500s on a host that hasn't hit that page yet.
    $_chkZoneCS = $db_conn->query("SHOW COLUMNS FROM sales_bdm_staff LIKE 'zone'");
    if ($_chkZoneCS && $_chkZoneCS->num_rows === 0) {
        $db_conn->query("ALTER TABLE sales_bdm_staff ADD COLUMN zone VARCHAR(100) NULL DEFAULT NULL AFTER monthly_target_amount");
    }
    $stmt_bridge = $db_conn->prepare("
        SELECT b.bdm_id, s.bdm_name, s.bdm_mobile, s.zone, s.account_status
        FROM salesbdm_company_bridge b
        JOIN sales_bdm_staff s ON s.id = b.bdm_id
        WHERE b.token = ? AND b.expires_at > NOW()
        LIMIT 1
    ");
    $stmt_bridge->bind_param('s', $_COOKIE['femi9_bdm_bridge']);
    $stmt_bridge->execute();
    $bridgeRow = $stmt_bridge->get_result()->fetch_assoc();
    $stmt_bridge->close();

    if (!$bridgeRow || ($bridgeRow['account_status'] ?? '') !== 'active') {
        setcookie('femi9_bdm_bridge', '', ['expires' => time() - 3600, 'path' => '/']);
        header('Location: ../salesbdm/index.php?sessionexpiry');
        exit;
    }

    // Sliding 30-minute expiry, extended on every valid request.
    $stmt_touch = $db_conn->prepare("UPDATE salesbdm_company_bridge SET expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE token = ?");
    $stmt_touch->bind_param('s', $_COOKIE['femi9_bdm_bridge']);
    $stmt_touch->execute();
    $stmt_touch->close();

    $Login_user_IDvl = (int)$bridgeRow['bdm_id'];
    $Login_user_TYPEvl = 'salesbdm';
    $salesBdmID = (int)$bridgeRow['bdm_id'];
    $_SESSION['LOGIN_USER_NAME'] = $bridgeRow['bdm_name'];
    $_SESSION['LOGIN_USER'] = $bridgeRow['bdm_mobile'];
    // Mirrors what salesbdm/checksession.php's own `SELECT *` produces, so
    // salesbdm/app-header.php (included on these shared pages too) can read
    // bdm_name/zone the same way regardless of which folder served the page.
    $result_LoGuserDtails = $bridgeRow;
    return;
}

// Check if user is logged in
if (!isset($_SESSION['LOGIN_USER']) || $_SESSION['LOGIN_USER'] === '') {
    $_SESSION['errorMessage'] = 'Session Expired. Please login again.';
    header('Location: index.php?sessionexpiry');
    exit;
}

// Defense-in-depth against the cookie-collision class of bug fixed above
// (session_name() call): if a non-company portal's session ever ends up
// read here again in the future, LOGIN_USER won't be an admin_log username
// and the lookup below would fail with the confusing "User account not
// found" message. Catch that case directly with a clear "please login
// again" instead. Not set at all (plain company login never sets this
// field) is still treated as fine — only a concrete OTHER portal type is
// rejected. Mirrors territory-partner/checksession.php's own equivalent
// guard.
if (isset($_SESSION['LOGIN_USER_TYPE']) && $_SESSION['LOGIN_USER_TYPE'] !== 'company') {
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['errorMessage'] = 'Invalid session. Please login again.';
    header('Location: index.php?sessionexpiry');
    exit;
}

// Session timeout check (5 hours of inactivity)
$timeout_duration = 18000; // 5 hours

if (isset($_SESSION['last_activity'])) {
    $elapsed_time = time() - $_SESSION['last_activity'];

    if ($elapsed_time > $timeout_duration) {
        // Session expired due to inactivity
        session_unset();
        session_destroy();
        session_start();
        $_SESSION['errorMessage'] = 'Session expired due to inactivity. Please login again.';
        header('Location: index.php?sessionexpiry');
        exit;
    }
}

// Update last activity time
$_SESSION['last_activity'] = time();

// Get user details from database
$log_username = $_SESSION['LOGIN_USER'];
$Login_user_IDvl = $_SESSION['LOGIN_USER_ID'] ?? '';
$Login_user_TYPEvl = $_SESSION['LOGIN_USER_TYPE'] ?? 'company';

// Fetch user details
$select_LoGuserDtails = "SELECT id, username, usertype FROM admin_log WHERE username = ? LIMIT 1";
$stmt_LoGuserDtails = mysqli_prepare($db_conn, $select_LoGuserDtails);
mysqli_stmt_bind_param($stmt_LoGuserDtails, "s", $log_username);
mysqli_stmt_execute($stmt_LoGuserDtails);
$fetch_LoGuserDtails = mysqli_stmt_get_result($stmt_LoGuserDtails);
$result_LoGuserDtails = mysqli_fetch_assoc($fetch_LoGuserDtails);
mysqli_stmt_close($stmt_LoGuserDtails);

// Check if user exists
if (!$result_LoGuserDtails) {
    session_unset();
    session_destroy();
    session_start();
    $_SESSION['errorMessage'] = 'User account not found. Please contact support.';
    header('Location: index.php');
    exit;
}

// Set additional session variables if not set (using correct column names)
if (!isset($_SESSION['LOGIN_USER_ID']) || empty($_SESSION['LOGIN_USER_ID'])) {
    $_SESSION['LOGIN_USER_ID'] = $result_LoGuserDtails['id']; // Changed from temp_id to id
}

// Set username as display name if name column doesn't exist
if (!isset($_SESSION['LOGIN_USER_NAME'])) {
    $_SESSION['LOGIN_USER_NAME'] = $result_LoGuserDtails['username']; // Using username instead of name
}

// All checks passed - user is authenticated
?>
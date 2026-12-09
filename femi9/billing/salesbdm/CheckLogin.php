<?php
session_start();
error_reporting(0);

// Load dependencies
require_once 'include/db-connect.php';
require_once __DIR__ . '/../shared/env-loader.php';

// Function to log login attempts
function logLoginAttempt($mobile, $success, $reason = '') {
    $logFile = __DIR__ . '/logs/login_attempts.log';
    $timestamp = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    $status = $success ? 'SUCCESS' : 'FAILED';

    $logEntry = "[$timestamp] $status | Mobile: $mobile | IP: $ip | Reason: $reason | User-Agent: $userAgent\n";
    file_put_contents($logFile, $logEntry, FILE_APPEND);
}

// Function to check rate limit
function checkLoginRateLimit($key, $maxAttempts = 5, $timeWindow = 900) {
    $rateLimitFile = __DIR__ . '/logs/login_rate_limit.json';

    if (!file_exists($rateLimitFile)) {
        return true;
    }

    $rateLimits = json_decode(file_get_contents($rateLimitFile), true);
    $now = time();

    if (isset($rateLimits[$key])) {
        if ($rateLimits[$key]['count'] >= $maxAttempts) {
            if (($now - $rateLimits[$key]['time']) < $timeWindow) {
                return false;
            }
        }
    }

    return true;
}


// Function to record a failed attempt (without this the limiter never triggers)
function recordFailedAttempt($key) {
    $rateLimitFile = __DIR__ . '/logs/login_rate_limit.json';
    $fp = @fopen($rateLimitFile, 'c+');
    if (!$fp) { return; }
    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $rateLimits = json_decode($raw ?: '[]', true);
        if (!is_array($rateLimits)) { $rateLimits = []; }
        $now = time();
        foreach ($rateLimits as $k => $v) {            // drop stale entries
            if (($now - ($v['time'] ?? 0)) > 3600) { unset($rateLimits[$k]); }
        }
        $count = ($rateLimits[$key]['count'] ?? 0) + 1;
        $rateLimits[$key] = ['count' => $count, 'time' => $now];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($rateLimits));
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

// Check if form was submitted
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['login'])) {
    header('Location: index.php');
    exit;
}

try {
    // CSRF Token validation
    if (!isset($_POST['csrf_token']) || empty($_POST['csrf_token'])) {
        // Regenerate token if missing
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    // Get and sanitize inputs
    $mobileNumber = preg_replace('/[^0-9]/', '', $_POST['signInEmail'] ?? '');
    $password = $_POST['signInPassword'] ?? '';

    // Validate inputs
    if (empty($mobileNumber) || empty($password)) {
        throw new Exception('Mobile number and password are required');
    }

    if (!preg_match('/^\d{10}$/', $mobileNumber)) {
        throw new Exception('Invalid mobile number format');
    }

    // Rate limiting
    $rateLimitKey = 'login_' . $mobileNumber . '_' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (!checkLoginRateLimit($rateLimitKey, 5, 900)) {
        logLoginAttempt($mobileNumber, false, 'Rate limit exceeded');
        throw new Exception('Too many login attempts. Please try again after 15 minutes.');
    }

    // Self-migrating soft-delete column (same pattern as territory_partners/
    // marketing_staff) — guarded here too so login never hard-fails if this
    // column hasn't been created yet on this environment.
    $_bdmDelCol = mysqli_query($db_conn, "SHOW COLUMNS FROM sales_bdm_staff LIKE 'deleted_at'");
    if ($_bdmDelCol && mysqli_num_rows($_bdmDelCol) === 0) {
        mysqli_query($db_conn, "ALTER TABLE sales_bdm_staff ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL");
    }

    // Query user from database
    $stmt = mysqli_prepare($db_conn,
        "SELECT id, bdm_name, password, bdm_email, bdm_mobile, account_status
         FROM sales_bdm_staff
         WHERE bdm_mobile = ? AND deleted_at IS NULL
         LIMIT 1"
    );

    if (!$stmt) {
        throw new Exception('Database error. Please try again later.');
    }

    mysqli_stmt_bind_param($stmt, "s", $mobileNumber);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $user = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    // Check if user exists
    if (!$user) {
        logLoginAttempt($mobileNumber, false, 'User not found');
        recordFailedAttempt($rateLimitKey);
        // Don't reveal if user exists or not (security best practice)
        throw new Exception('Invalid mobile number or password');
    }

    // Check if account is active
    if ($user['account_status'] != 'active') {
        logLoginAttempt($mobileNumber, false, 'Account inactive');
        throw new Exception('Your account is inactive. Please contact support.');
    }

    // Verify password — hashed (bcrypt); legacy plain-text rows are accepted
    // once and re-stored as a hash on this successful login.
    require_once __DIR__ . '/../shared/PasswordService.php';
    $isPasswordValid = femi_password_verify($db_conn, $password, (string)$user['password'], 'sales_bdm_staff', 'id', $user['id']);

    if (!$isPasswordValid) {
        logLoginAttempt($mobileNumber, false, 'Invalid password');
        recordFailedAttempt($rateLimitKey);
        throw new Exception('Invalid mobile number or password');
    }

    // A Chief BDM/BDM who is also a company staff member (same mobile number
    // in both sales_bdm_staff and admin_log) gets a "which account?" chooser
    // instead of always landing on the Sales BDM dashboard — only when the
    // SAME password they just typed also matches the company account, so
    // this never fires for someone who merely shares a mobile number by
    // coincidence with a different password.
    $stmtAdmin = mysqli_prepare($db_conn, "SELECT id, password FROM admin_log WHERE username = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtAdmin, "s", $mobileNumber);
    mysqli_stmt_execute($stmtAdmin);
    $adminUser = mysqli_stmt_get_result($stmtAdmin)->fetch_assoc();
    mysqli_stmt_close($stmtAdmin);

    if ($adminUser) {
        $companyPasswordValid = femi_password_check($password, (string)$adminUser['password'])['valid'];
        if ($companyPasswordValid) {
            session_regenerate_id(true);
            $_SESSION['pending_switch_bdm_id'] = $user['id'];
            $_SESSION['pending_switch_bdm_mobile'] = $user['bdm_mobile'];
            $_SESSION['pending_switch_bdm_name'] = $user['bdm_name'];
            $_SESSION['pending_switch_admin_id'] = $adminUser['id'];
            $_SESSION['pending_switch_admin_username'] = $mobileNumber;
            logLoginAttempt($mobileNumber, true, 'Dual account — sent to chooser');
            header('Location: index.php');
            exit;
        }
    }

    // Login successful - Create session
    require_once __DIR__ . '/include/LoginHelpers.php';
    $bridgeToken = finalizeSalesBdmSession($db_conn, $user);

    // Log successful login
    logLoginAttempt($mobileNumber, true, 'Login successful');

    // Clear rate limit on successful login
    $rateLimitFile = __DIR__ . '/logs/login_rate_limit.json';
    if (file_exists($rateLimitFile)) {
        $rateLimits = json_decode(file_get_contents($rateLimitFile), true);
        unset($rateLimits[$rateLimitKey]);
        file_put_contents($rateLimitFile, json_encode($rateLimits));
    }

    // Redirect through the bridge so this portal's own session cookie
    // (femi9_salesbdm_sess) gets the login, not whatever cookie this
    // request happened to run under.
    header('Location: switch-login-central.php?token=' . urlencode($bridgeToken));
    exit;

} catch (Exception $e) {
    $_SESSION['errorMessage'] = $e->getMessage();
    header('Location: index.php');
    exit;
}
?>

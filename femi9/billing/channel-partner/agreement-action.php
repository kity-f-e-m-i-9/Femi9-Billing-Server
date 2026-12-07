<?php require_once __DIR__ . '/../shared/safe-upload.php';
include("checksession.php");
require_once __DIR__ . '/../shared/AgreementService.php';
require_once __DIR__ . '/../shared/KycImageCompressor.php';
include("config.php");
error_reporting(0);
// See the same fix in territory-partner/agreement-action.php — compressKycImage()
// decodes the uploaded PAN card photo via GD at full original pixel
// resolution, which can exceed this server's default 128M memory_limit for a
// high-resolution phone photo, fataling with HTTP 500 for whichever partner's
// phone happens to take a high-enough-resolution shot. Same fix mirrored here
// for the CP side (identical compressKycImage() call at the same point).
ini_set('memory_limit', '512M');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: agreement.php');
    exit;
}

$cp_id = (int) $Login_user_IDvl;
ensure_agreement_tables($db_conn);

// Refuse if already locked — never overwrite a submitted, signed agreement.
$check = $db_conn->prepare("SELECT is_locked FROM channel_partner_agreements WHERE channel_partner_id = ?");
$check->bind_param('i', $cp_id);
$check->execute();
$existing = $check->get_result()->fetch_assoc();
$check->close();
if ($existing && (int) $existing['is_locked'] === 1) {
    $_SESSION['errorMessage'] = "This agreement has already been signed and cannot be edited.";
    header('Location: agreement.php');
    exit;
}

$agreementDate  = $_POST['agreement_date'] ?? date('Y-m-d');
$agreementPlace = trim($_POST['agreement_place'] ?? '');
$depositMode    = trim($_POST['deposit_mode'] ?? '');
$depositRef     = trim($_POST['deposit_txn_ref'] ?? '');
$cpDesignation  = trim($_POST['cp_designation'] ?? '');
$cpSignature    = $_POST['cp_signature'] ?? '';
$w1Name         = trim($_POST['witness1_name'] ?? '');
$w1Address      = trim($_POST['witness1_address'] ?? '');
$w1Signature    = $_POST['witness1_signature'] ?? '';
$w2Name         = trim($_POST['witness2_name'] ?? '');
$w2Address      = trim($_POST['witness2_address'] ?? '');
$w2Signature    = $_POST['witness2_signature'] ?? '';

// Only Place and the CP's own signature are mandatory — witnesses are
// optional. Confirmed 2026-09-28.
if ($agreementPlace === '' || $cpSignature === '') {
    $_SESSION['errorMessage'] = "Please fill in the Place and provide your signature before submitting.";
    header('Location: agreement.php');
    exit;
}

$existingAgreement = get_or_create_cp_agreement($db_conn, $cp_id); // ensures a row exists to UPDATE

// PAN card: required once, kept as-is on re-sign if no new file is chosen.
$panCardPath = $existingAgreement['pan_card_path'] ?? null;
if (!empty($_FILES['pan_card']['name'])) {
    $ext = strtolower(pathinfo($_FILES['pan_card']['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'], true)) {
        $_SESSION['errorMessage'] = "PAN card must be a JPG, PNG or PDF file.";
        header('Location: agreement.php');
        exit;
    }
    if ($_FILES['pan_card']['size'] > 5 * 1024 * 1024) {
        $_SESSION['errorMessage'] = "PAN card file must be under 5 MB.";
        header('Location: agreement.php');
        exit;
    }
    $uploadDir = __DIR__ . '/kyc_documents/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
    $tmpName = $_FILES['pan_card']['tmp_name'];
    if ($ext === 'pdf') {
        $newName = 'pan_cp_' . $cp_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.pdf';
        if (safe_move_uploaded_file($tmpName, $uploadDir . $newName)) {
            $panCardPath = $newName;
        }
    } else {
        // Re-encoded to JPEG regardless of source format, so the stored
        // extension is always .jpg here.
        $newName = 'pan_cp_' . $cp_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.jpg';
        if (compressKycImage($tmpName, $uploadDir . $newName)) {
            $panCardPath = $newName;
        }
    }
}
if (empty($panCardPath)) {
    $_SESSION['errorMessage'] = "Please upload your PAN card before submitting.";
    header('Location: agreement.php');
    exit;
}

// Snapshot the CP's own profile fields as they stand right now, so a later
// edit by the Company (e.g. via Manage Channel Partner) can be detected
// and highlighted on this page next time it's opened.
$stmtCp = $db_conn->prepare("SELECT name, company_name, address, mobile, email,
    branch_line1, branch_line2, branch_city, branch_district, branch_state, branch_country, branch_pincode
    FROM channel_partners WHERE id = ?");
$stmtCp->bind_param('i', $cp_id);
$stmtCp->execute();
$cpProfile = $stmtCp->get_result()->fetch_assoc() ?: [];
$stmtCp->close();
$snapName        = $cpProfile['name'] ?? '';
$snapCompanyName = $cpProfile['company_name'] ?? '';
$snapAddress     = partner_billing_address_line($cpProfile);
$snapMobile      = $cpProfile['mobile'] ?? '';
$snapEmail       = $cpProfile['email'] ?? '';

// Snapshot the wording as currently effective (shared template or this CP's
// own override) too, so a later edit to the clauses can be highlighted
// paragraph-by-paragraph next time this page renders.
$snapBodyHtml = get_effective_agreement_body($db_conn, $existingAgreement, 'channel_partner');

$stmt = $db_conn->prepare(
    "UPDATE channel_partner_agreements SET
        agreement_date = ?, agreement_place = ?, deposit_mode = ?, deposit_txn_ref = ?,
        cp_designation = ?, cp_signature = ?, pan_card_path = ?,
        witness1_name = ?, witness1_address = ?, witness1_signature = ?,
        witness2_name = ?, witness2_address = ?, witness2_signature = ?,
        snap_name = ?, snap_company_name = ?, snap_address = ?, snap_mobile = ?, snap_email = ?,
        snap_body_html = ?,
        signed_at = NOW(), is_locked = 1
     WHERE channel_partner_id = ?"
);
$stmt->bind_param(
    'sssssssssssssssssssi',
    $agreementDate, $agreementPlace, $depositMode, $depositRef,
    $cpDesignation, $cpSignature, $panCardPath,
    $w1Name, $w1Address, $w1Signature,
    $w2Name, $w2Address, $w2Signature,
    $snapName, $snapCompanyName, $snapAddress, $snapMobile, $snapEmail,
    $snapBodyHtml,
    $cp_id
);
$stmt->execute();
$stmt->close();

$_SESSION['sucMessage'] = "Agreement signed and submitted successfully.";
header('Location: agreement.php');
exit;

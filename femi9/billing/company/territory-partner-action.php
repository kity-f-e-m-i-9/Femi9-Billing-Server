<?php require_once __DIR__ . '/../shared/safe-upload.php';
include("checksession.php");
require_once("include/PermissionCheck.php");
error_reporting(0);

// CSRF check
if (empty($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    header("Location: manage-territory-partner");
    exit;
}

// Schema migration — add columns if missing
$_tp_cols = [
    'company_name'        => "VARCHAR(255) DEFAULT NULL AFTER name",
    'referral_id'         => "VARCHAR(100) DEFAULT NULL AFTER company_name",
    'referral_type'       => "VARCHAR(20) DEFAULT NULL AFTER referral_id",
    'referral_percentage' => "DECIMAL(5,2) DEFAULT NULL AFTER referral_type",
    'branch_line1'        => "VARCHAR(255) DEFAULT NULL AFTER gstin",
    'branch_line2'     => "VARCHAR(255) DEFAULT NULL AFTER branch_line1",
    'branch_city'      => "VARCHAR(100) DEFAULT NULL AFTER branch_line2",
    'branch_district'  => "VARCHAR(100) DEFAULT NULL AFTER branch_city",
    // Sales-territory district, auto-tracked from the picked Firka
    // location(s) — NOT the same thing as branch_district above (a real
    // postal Billing Address field someone types by hand and can
    // legitimately name a different place). Only this column drives Sales
    // BDM territory matching — see resolveAssignedDistrictFromLocations()
    // below and salesbdm/include/BdmTpScope.php's getBdmAssignedTpIds().
    'assigned_district'=> "VARCHAR(100) DEFAULT NULL AFTER branch_district",
    'branch_state'     => "VARCHAR(100) DEFAULT NULL AFTER branch_district",
    'branch_country'   => "VARCHAR(100) DEFAULT NULL AFTER branch_state",
    'branch_pincode'   => "VARCHAR(20)  DEFAULT NULL AFTER branch_country",
    'delivery_line1'   => "VARCHAR(255) DEFAULT NULL AFTER branch_pincode",
    'delivery_line2'   => "VARCHAR(255) DEFAULT NULL AFTER delivery_line1",
    'delivery_city'    => "VARCHAR(100) DEFAULT NULL AFTER delivery_line2",
    'delivery_district'=> "VARCHAR(100) DEFAULT NULL AFTER delivery_city",
    'delivery_state'   => "VARCHAR(100) DEFAULT NULL AFTER delivery_district",
    'delivery_country' => "VARCHAR(100) DEFAULT NULL AFTER delivery_state",
    'delivery_pincode' => "VARCHAR(20)  DEFAULT NULL AFTER delivery_country",
];
foreach ($_tp_cols as $_col => $_def) {
    $_r = $db_conn->query("SHOW COLUMNS FROM territory_partners LIKE '$_col'");
    if ($_r && $_r->num_rows === 0) {
        $db_conn->query("ALTER TABLE territory_partners ADD COLUMN `$_col` $_def");
    }
}

// A Sales BDM session may only insert/edit within their own assigned
// districts — used below to filter submitted location_ids and, on update,
// to verify the TP being edited actually belongs to this BDM.
$_isBdm = ($Login_user_TYPEvl ?? '') === 'salesbdm';
if ($_isBdm) {
    require_once __DIR__ . '/../salesbdm/include/BdmTpScope.php';
}
require_once __DIR__ . '/../shared/PartnerLocationDistrict.php';

$action = $_POST['action'] ?? '';

// ── INSERT ────────────────────────────────────────────────────────────────────
if ($action === 'insert-territory-partner') {
    requirePermission('territory_partner_edit');
    // 2026-12-23: per-Role Add control for a Sales BDM, on top of
    // requirePermission()'s blanket salesbdm allow above.
    if ($_isBdm) {
        require_once __DIR__ . '/../shared/PortalRolePermissions.php';
        requirePortalPageAccess($db_conn, 'salesbdm', (int)$salesBdmID, 'territory_partner_manage', 'add');
    }

    $name                = trim($_POST['tp_name']                ?? '');
    $company_name        = trim($_POST['tp_company_name']        ?? '');
    $referral_id         = trim($_POST['tp_referral_id']         ?? '') ?: null;
    $referral_type       = trim($_POST['tp_referral_type']       ?? '') ?: null;
    $referral_percentage = strlen(trim($_POST['tp_referral_percentage'] ?? '')) ? (float)$_POST['tp_referral_percentage'] : null;
    $mobile              = trim($_POST['tp_mobile']              ?? '');
    $email               = trim($_POST['tp_email']               ?? '') ?: null;
    $gstin               = trim($_POST['tp_gstin']               ?? '') ?: null;
    $branch_line1        = trim($_POST['tp_branch_line1']        ?? '');
    $branch_line2        = trim($_POST['tp_branch_line2']        ?? '') ?: null;
    $branch_city       = trim($_POST['tp_branch_city']      ?? '') ?: null;
    $branch_district   = trim($_POST['tp_branch_district']  ?? '') ?: null;
    $branch_state      = trim($_POST['tp_branch_state']     ?? '') ?: null;
    $branch_country    = trim($_POST['tp_branch_country']   ?? '') ?: null;
    $branch_pincode    = trim($_POST['tp_branch_pincode']   ?? '') ?: null;
    $delivery_line1    = trim($_POST['tp_delivery_line1']   ?? '');
    $delivery_line2    = trim($_POST['tp_delivery_line2']   ?? '') ?: null;
    $delivery_city     = trim($_POST['tp_delivery_city']    ?? '') ?: null;
    $delivery_district = trim($_POST['tp_delivery_district']?? '') ?: null;
    $delivery_state    = trim($_POST['tp_delivery_state']   ?? '') ?: null;
    $delivery_country  = trim($_POST['tp_delivery_country'] ?? '') ?: null;
    $delivery_pincode  = trim($_POST['tp_delivery_pincode'] ?? '') ?: null;
    $is_active         = (int)($_POST['tp_active'] ?? 1);
    $raw_password      = trim($_POST['tp_password'] ?? '') ?: 'Partner@123';
    $password_hash     = password_hash($raw_password, PASSWORD_DEFAULT);
    $created_by        = $_SESSION['LOGIN_USER'] ?? '';
    $location_ids      = array_filter(array_map('intval', $_POST['location_ids'] ?? []));
    if ($_isBdm) {
        $location_ids = array_values(array_filter($location_ids, fn($lid) => isLocationInBdmDistricts($db_conn, (int)$salesBdmID, $lid)));
    }
    // Sales-territory district — auto-tracked from the picked Firka, kept
    // completely separate from branch_district (Billing Address) above.
    $assigned_district = resolveAssignedDistrictFromLocations($db_conn, $location_ids);

    if (!$name || !$company_name || !$mobile || !$branch_line1 || !$delivery_line1) {
        header("Location: add-territory-partner?error=1");
        exit;
    }
    $branch_line1   = $branch_line1   ?: null;
    $delivery_line1 = $delivery_line1 ?: null;

    // Check mobile uniqueness — excludes soft-deleted TPs (deleted_at IS NOT
    // NULL) so a re-onboarded number isn't falsely blocked by its own
    // deleted history.
    $chk = $db_conn->prepare("SELECT id FROM territory_partners WHERE mobile = ? AND deleted_at IS NULL");
    $chk->bind_param("s", $mobile);
    $chk->execute();
    if ($chk->get_result()->num_rows > 0) {
        $chk->close();
        header("Location: add-territory-partner?mobiletaken=1&tp_name=" . urlencode($name) .
               "&tp_email=" . urlencode($email ?? '') .
               "&tp_gstin=" . urlencode($gstin ?? '') .
               "&tp_mobile=" . urlencode($mobile));
        exit;
    }
    $chk->close();

    // Handle photo upload — saved to the single shared tp_photo folder
    // (billing/tp_photo/, a sibling of company/ and super-stockist/, NOT
    // shared/tp_photo — shared/.htaccess denies all direct web access to
    // that whole directory) so a TP onboarded via super-stockist shows its
    // photo here too, and vice versa. Both logins' action files and every
    // display page point at this same folder.
    $photo = null;
    if (!empty($_FILES['tp_photo']['name'])) {
        $ext     = strtolower(pathinfo($_FILES['tp_photo']['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg','jpeg','png','gif','webp'];
        if (in_array($ext, $allowed) && $_FILES['tp_photo']['size'] <= 2097152) {
            $filename = 'tp_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $tpPhotoDir = __DIR__ . '/../tp_photo';
            if (!is_dir($tpPhotoDir)) { mkdir($tpPhotoDir, 0755, true); }
            $dest     = $tpPhotoDir . '/' . $filename;
            if (safe_move_uploaded_file($_FILES['tp_photo']['tmp_name'], $dest)) {
                $photo = $filename;
            }
        }
    }

    $db_conn->begin_transaction();
    try {
        // Lock the sequence row, increment, read — atomic under the transaction lock
        $db_conn->query("SELECT last_val FROM tp_id_sequence WHERE id = 1 FOR UPDATE");
        $db_conn->query("UPDATE tp_id_sequence SET last_val = last_val + 1 WHERE id = 1");
        $seq_res = $db_conn->query("SELECT last_val FROM tp_id_sequence WHERE id = 1");
        $next_num = (int)$seq_res->fetch_assoc()['last_val'];
        $tp_id = 'TP-' . str_pad($next_num, 4, '0', STR_PAD_LEFT);

        $stmt = $db_conn->prepare("
            INSERT INTO territory_partners
                (tp_id, name, company_name, referral_id, referral_type, referral_percentage, mobile, email, gstin,
                 branch_line1, branch_line2, branch_city, branch_district, assigned_district, branch_state, branch_country, branch_pincode,
                 delivery_line1, delivery_line2, delivery_city, delivery_district, delivery_state, delivery_country, delivery_pincode,
                 photo, is_active, password, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("sssssdsssssssssssssssssssiss",
            $tp_id, $name, $company_name, $referral_id, $referral_type, $referral_percentage, $mobile, $email, $gstin,
            $branch_line1, $branch_line2, $branch_city, $branch_district, $assigned_district, $branch_state, $branch_country, $branch_pincode,
            $delivery_line1, $delivery_line2, $delivery_city, $delivery_district, $delivery_state, $delivery_country, $delivery_pincode,
            $photo, $is_active, $password_hash, $created_by
        );
        $stmt->execute();
        $new_id = $db_conn->insert_id;
        $stmt->close();

        // Assign locations
        if (!empty($location_ids)) {
            require_once __DIR__ . '/../shared/TpFirkaAssignmentLog.php';
            syncTpFirkaAssignments($db_conn, $new_id, $location_ids, $created_by);
        }

        // New TP's role_id is left NULL on purpose — getPortalLoginRoleId()
        // (shared/PortalRolePermissions.php) self-heals a NULL into that
        // portal's "Full Access" role the first time it's resolved (first
        // login or first time Edit is opened), so nothing extra is needed
        // here for a brand-new TP to start with full access as before.

        $db_conn->commit();
        header("Location: manage-territory-partner?addesuccess=1");
        exit;

    } catch (Exception $e) {
        $db_conn->rollback();
        header("Location: add-territory-partner?error=1");
        exit;
    }
}

// ── UPDATE ────────────────────────────────────────────────────────────────────
if ($action === 'update-territory-partner') {
    requirePermission('territory_partner_edit');
    // 2026-12-23: per-Role Edit control for a Sales BDM, on top of
    // requirePermission()'s blanket salesbdm allow above.
    if ($_isBdm) {
        require_once __DIR__ . '/../shared/PortalRolePermissions.php';
        requirePortalPageAccess($db_conn, 'salesbdm', (int)$salesBdmID, 'territory_partner_manage', 'edit');
    }

    $tp_id_raw           = $_POST['tp_db_id'] ?? '';
    $tp_db_id            = (int)base64_decode($tp_id_raw);
    $name                = trim($_POST['tp_name']                ?? '');
    $company_name        = trim($_POST['tp_company_name']        ?? '');
    $referral_id         = trim($_POST['tp_referral_id']         ?? '') ?: null;
    $referral_type       = trim($_POST['tp_referral_type']       ?? '') ?: null;
    $referral_percentage = strlen(trim($_POST['tp_referral_percentage'] ?? '')) ? (float)$_POST['tp_referral_percentage'] : null;
    $mobile              = trim($_POST['tp_mobile']              ?? '');
    $email               = trim($_POST['tp_email']               ?? '') ?: null;
    $gstin               = trim($_POST['tp_gstin']               ?? '') ?: null;
    $branch_line1      = trim($_POST['tp_branch_line1']     ?? '');
    $branch_line2      = trim($_POST['tp_branch_line2']     ?? '') ?: null;
    $branch_city       = trim($_POST['tp_branch_city']      ?? '') ?: null;
    $branch_district   = trim($_POST['tp_branch_district']  ?? '') ?: null;
    $branch_state      = trim($_POST['tp_branch_state']     ?? '') ?: null;
    $branch_country    = trim($_POST['tp_branch_country']   ?? '') ?: null;
    $branch_pincode    = trim($_POST['tp_branch_pincode']   ?? '') ?: null;
    $delivery_line1    = trim($_POST['tp_delivery_line1']   ?? '');
    $delivery_line2    = trim($_POST['tp_delivery_line2']   ?? '') ?: null;
    $delivery_city     = trim($_POST['tp_delivery_city']    ?? '') ?: null;
    $delivery_district = trim($_POST['tp_delivery_district']?? '') ?: null;
    $delivery_state    = trim($_POST['tp_delivery_state']   ?? '') ?: null;
    $delivery_country  = trim($_POST['tp_delivery_country'] ?? '') ?: null;
    $delivery_pincode  = trim($_POST['tp_delivery_pincode'] ?? '') ?: null;
    $is_active         = (int)($_POST['tp_active'] ?? 1);
    $created_by        = $_SESSION['LOGIN_USER'] ?? '';
    $location_ids      = array_filter(array_map('intval', $_POST['location_ids'] ?? []));

    if ($_isBdm) {
        $_myTpIds = getBdmAssignedTpIds($db_conn, (int)$salesBdmID, true);
        if (!in_array($tp_db_id, $_myTpIds, true)) { header("Location: manage-territory-partner"); exit; }
        $location_ids = array_values(array_filter($location_ids, fn($lid) => isLocationInBdmDistricts($db_conn, (int)$salesBdmID, $lid)));
    }
    $assigned_district = resolveAssignedDistrictFromLocations($db_conn, $location_ids);

    if (!$tp_db_id || !$name || !$company_name || !$mobile || !$branch_line1 || !$delivery_line1) {
        header("Location: manage-territory-partner?error=1");
        exit;
    }
    $branch_line1   = $branch_line1   ?: null;
    $delivery_line1 = $delivery_line1 ?: null;

    // Check mobile uniqueness excluding self and soft-deleted TPs
    $chk = $db_conn->prepare("SELECT id FROM territory_partners WHERE mobile = ? AND id != ? AND deleted_at IS NULL");
    $chk->bind_param("si", $mobile, $tp_db_id);
    $chk->execute();
    if ($chk->get_result()->num_rows > 0) {
        $chk->close();
        header("Location: edit-territory-partner?tpid=" . urlencode($tp_id_raw) . "&mobiletaken=1");
        exit;
    }
    $chk->close();

    // Fetch current photo so we can delete the old file if a new one is uploaded
    $old_photo_res = $db_conn->prepare("SELECT photo, is_active FROM territory_partners WHERE id = ?");
    $old_photo_res->bind_param("i", $tp_db_id);
    $old_photo_res->execute();
    $old_tp_row = $old_photo_res->get_result()->fetch_assoc();
    $old_photo = $old_tp_row['photo'] ?? null;
    $old_is_active = (int)($old_tp_row['is_active'] ?? $is_active);
    $old_photo_res->close();

    // Handle photo upload — same shared billing/tp_photo/ folder, see the
    // create-path comment above.
    $photo_update = '';
    if (!empty($_FILES['tp_photo']['name'])) {
        $ext     = strtolower(pathinfo($_FILES['tp_photo']['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg','jpeg','png','gif','webp'];
        if (in_array($ext, $allowed) && $_FILES['tp_photo']['size'] <= 2097152) {
            $filename = 'tp_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $tpPhotoDir = __DIR__ . '/../tp_photo';
            if (!is_dir($tpPhotoDir)) { mkdir($tpPhotoDir, 0755, true); }
            $dest     = $tpPhotoDir . '/' . $filename;
            if (safe_move_uploaded_file($_FILES['tp_photo']['tmp_name'], $dest)) {
                $photo_update = $filename;
            }
        }
    }

    $db_conn->begin_transaction();
    try {
        if ($photo_update) {
            $stmt = $db_conn->prepare("
                UPDATE territory_partners
                SET name=?, company_name=?, referral_id=?, referral_type=?, referral_percentage=?, mobile=?, email=?, gstin=?,
                    branch_line1=?, branch_line2=?, branch_city=?, branch_district=?, assigned_district=?, branch_state=?, branch_country=?, branch_pincode=?,
                    delivery_line1=?, delivery_line2=?, delivery_city=?, delivery_district=?, delivery_state=?, delivery_country=?, delivery_pincode=?,
                    photo=?, is_active=?, updated_by=?
                WHERE id=?
            ");
            $stmt->bind_param("ssssdsssssssssssssssssssisi",
                $name, $company_name, $referral_id, $referral_type, $referral_percentage, $mobile, $email, $gstin,
                $branch_line1, $branch_line2, $branch_city, $branch_district, $assigned_district, $branch_state, $branch_country, $branch_pincode,
                $delivery_line1, $delivery_line2, $delivery_city, $delivery_district, $delivery_state, $delivery_country, $delivery_pincode,
                $photo_update, $is_active, $created_by, $tp_db_id
            );
        } else {
            $stmt = $db_conn->prepare("
                UPDATE territory_partners
                SET name=?, company_name=?, referral_id=?, referral_type=?, referral_percentage=?, mobile=?, email=?, gstin=?,
                    branch_line1=?, branch_line2=?, branch_city=?, branch_district=?, assigned_district=?, branch_state=?, branch_country=?, branch_pincode=?,
                    delivery_line1=?, delivery_line2=?, delivery_city=?, delivery_district=?, delivery_state=?, delivery_country=?, delivery_pincode=?,
                    is_active=?, updated_by=?
                WHERE id=?
            ");
            $stmt->bind_param("ssssdssssssssssssssssssisi",
                $name, $company_name, $referral_id, $referral_type, $referral_percentage, $mobile, $email, $gstin,
                $branch_line1, $branch_line2, $branch_city, $branch_district, $assigned_district, $branch_state, $branch_country, $branch_pincode,
                $delivery_line1, $delivery_line2, $delivery_city, $delivery_district, $delivery_state, $delivery_country, $delivery_pincode,
                $is_active, $created_by, $tp_db_id
            );
        }
        $stmt->execute();
        $stmt->close();

        // Delete old photo file after successful DB update
        if ($photo_update && $old_photo) {
            // New shared location first; old company/tp_photo/ as a fallback
            // for a photo uploaded before this folder was centralized.
            $old_path = __DIR__ . '/../tp_photo/' . $old_photo;
            if (!file_exists($old_path)) { $old_path = __DIR__ . '/tp_photo/' . $old_photo; }
            if (file_exists($old_path)) @unlink($old_path);
        }

        // Re-sync locations — only touches what actually changed (see
        // shared/TpFirkaAssignmentLog.php's header comment for the bug this
        // replaced: blind delete-all-then-reinsert-all was resetting every
        // held Firka's assigned_at to "now" on every save, even an edit
        // that never touched the Firka list at all). For a Sales BDM edit,
        // $location_ids is already filtered to their own districts (line
        // ~237 above) — $removalScope repeats that same filter against the
        // TP's EXISTING Firkas, so a Firka in a district outside this BDM's
        // own scope is never treated as "removed" just because their form
        // never showed it.
        require_once __DIR__ . '/../shared/TpFirkaAssignmentLog.php';
        $removalScope = null;
        if ($_isBdm) {
            $_existingLocRes = $db_conn->prepare("SELECT location_id FROM territory_partner_locations WHERE territory_partner_id = ?");
            $_existingLocRes->bind_param('i', $tp_db_id);
            $_existingLocRes->execute();
            $removalScope = [];
            foreach ($_existingLocRes->get_result()->fetch_all(MYSQLI_ASSOC) as $_row) {
                $_lid = (int)$_row['location_id'];
                if (isLocationInBdmDistricts($db_conn, (int)$salesBdmID, $_lid)) { $removalScope[] = $_lid; }
            }
            $_existingLocRes->close();
        }
        syncTpFirkaAssignments($db_conn, $tp_db_id, $location_ids, $created_by, $removalScope);

        // Role (shared/PortalRolePermissions.php) — kept as its own tiny,
        // separate UPDATE rather than folded into the big column list above,
        // so this never risks a bind_param type-string miscount on that
        // already-long statement.
        if (isset($_POST['tp_role_id'])) {
            require_once __DIR__ . '/../shared/PortalRolePermissions.php';
            ensurePortalRoleIdColumn($db_conn, 'territory_partners');
            $tp_role_id = (int) $_POST['tp_role_id'];
            $stmt_role = $db_conn->prepare("UPDATE territory_partners SET role_id=? WHERE id=?");
            $stmt_role->bind_param("ii", $tp_role_id, $tp_db_id);
            $stmt_role->execute();
            $stmt_role->close();
        }

        $db_conn->commit();

        require_once __DIR__ . '/../shared/TpStatusHistory.php';
        logTpStatusChange($db_conn, $tp_db_id, $old_is_active, $is_active);

        header("Location: manage-territory-partner?updatedSuccess=1");
        exit;

    } catch (Exception $e) {
        $db_conn->rollback();
        header("Location: edit-territory-partner?tpid=" . urlencode($tp_id_raw) . "&error=1");
        exit;
    }
}

// Fallback
header("Location: manage-territory-partner");
exit;

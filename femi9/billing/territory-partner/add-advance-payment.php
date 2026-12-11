<?php
include("checksession.php");
require_once __DIR__ . "/../shared/PortalRolePermissions.php"; requirePortalPageAccess($db_conn, "tp", (int)$Login_user_IDvl, "advance_payment_add", "add");
include("config.php");
require_once __DIR__ . '/../shared/TpApproverContext.php';
require_once __DIR__ . '/../shared/TpProductType.php';
error_reporting(0);

date_default_timezone_set("Asia/Kolkata");
$title = "Advance Payment";

tpEnsureAdvanceWalletColumns($db_conn);

// If this TP has an assigned SS, they choose per-submission whether Company
// or that SS reviews it — otherwise the "Super Stockist" option never
// renders at all and everything behaves exactly as before (this is the
// pre-existing concept — kept exactly as-is). When arriving from
// add-purchase-order.php (?approver=ss), default the radio to whatever was
// chosen there so the two pages stay in sync.
$assignedSs = tpGetAssignedSs($db_conn, (int)$Login_user_IDvl);
$defaultApprover = tpResolveApprover($db_conn, (int)$Login_user_IDvl, $_GET['approver'] ?? null);

// "Channel Partner" is a new, separate 3rd option (2026-12-04) alongside the
// pre-existing Company/Super-Stockist choice above — it stays company-routed
// underneath (same approver_type='company' as plain Company), it only tags
// which of the TP's own Divisions (and that division's own CP) this payment
// is for. $sourceType just drives which panel is SHOWN; it's 'ss' only when
// $defaultApprover itself actually resolved to 'ss' (i.e. this TP really has
// an assigned SS and picked it) — never a free, unassigned SS choice.
$requestedSourceType = $_GET['source_type'] ?? null;
$sourceType = ($requestedSourceType === 'channel_partner' && $defaultApprover['type'] === 'company')
    ? 'channel_partner'
    : ($defaultApprover['type'] === 'ss' ? 'ss' : 'company');

$ownDivisions = tpGetOwnDivisions($db_conn, (int)$Login_user_IDvl);
$selectedDivisionId = $sourceType === 'channel_partner' ? (int)($_GET['division_id'] ?? 0) : 0;

// When arriving from add-purchase-order.php (order total exceeds available
// balance), this payment MUST fund that same PO's wallet — locked, not a
// free choice, same reasoning as $defaultApprover above. Otherwise the TP
// picks via the type selector below, reloading with ?type= like the
// approver switcher does.
$returnToPo = ($_GET['return_to'] ?? '') === 'po';
$productType = tpResolveProductType($_GET['type'] ?? null);
// Kept as its own name too since Phase 1's bounce-back-to-PO logic already
// reads $returnToPoType — same value, just the historical name at that call site.
$returnToPoType = $productType;

// Available advance balance — same query used everywhere else this figure
// is shown (add-purchase-order.php, dashboard.php, mis-report.php); the
// three-condition filter (balance_amount > 0 AND status != 'fully_adjusted'
// AND deleted_at IS NULL) was the subject of two prior bugfixes and must be
// kept exactly as-is. Now also scoped to the approver pool AND the wallet
// this submission will be routed to.
$balStmt = mysqli_prepare($db_conn,
    "SELECT COALESCE(SUM(balance_amount), 0) AS bal
     FROM tp_advance_payments WHERE territory_partner_id = ? AND balance_amount > 0 AND status != 'fully_adjusted' AND deleted_at IS NULL
       AND approver_type = ? AND approver_ss_id <=> ? AND product_type = ?"
);
mysqli_stmt_bind_param($balStmt, "isis", $Login_user_IDvl, $defaultApprover['type'], $defaultApprover['ss_id'], $productType);
mysqli_stmt_execute($balStmt);
$advBalance = (float)(mysqli_stmt_get_result($balStmt)->fetch_assoc()['bal'] ?? 0);
mysqli_stmt_close($balStmt);

// Self-migrating: see upload-advance-payment-screenshot.php for the full
// rationale — tracks whether a draft originated from a PO redirect vs a
// direct visit, so a PO's excess amount never resurfaces on an unrelated
// later visit.
$_sourceCol = $db_conn->query("SHOW COLUMNS FROM tp_advance_payment_submissions LIKE 'source'");
if ($_sourceCol && $_sourceCol->num_rows === 0) {
    $db_conn->query("ALTER TABLE tp_advance_payment_submissions ADD COLUMN source VARCHAR(10) NOT NULL DEFAULT 'direct' AFTER note");
}

// This TP's most recent in-progress draft submission (if any) — resumable
// if the TP reloads mid-upload, same as add-purchase-order.php's unlinked
// (po_id IS NULL) screenshot draft.
$draftSubmission = null;
$draftStmt = mysqli_prepare($db_conn,
    "SELECT id, amount, payment_date, payment_mode, reference_number, note, source, product_type
     FROM tp_advance_payment_submissions
     WHERE territory_partner_id = ? AND status = 'draft' AND product_type = ? ORDER BY id DESC LIMIT 1"
);
mysqli_stmt_bind_param($draftStmt, "is", $Login_user_IDvl, $productType);
mysqli_stmt_execute($draftStmt);
$draftSubmission = mysqli_stmt_get_result($draftStmt)->fetch_assoc() ?: null;
mysqli_stmt_close($draftStmt);

$draftScreenshots = [];
if ($draftSubmission) {
    $scrStmt = mysqli_prepare($db_conn,
        "SELECT id, status, detected_amount, reference_number, rejection_reason, file_path
         FROM tp_advance_payment_screenshots WHERE submission_id = ? ORDER BY id ASC"
    );
    mysqli_stmt_bind_param($scrStmt, "i", $draftSubmission['id']);
    mysqli_stmt_execute($scrStmt);
    $scrRes = mysqli_stmt_get_result($scrStmt);
    while ($s = mysqli_fetch_assoc($scrRes)) $draftScreenshots[] = $s;
    mysqli_stmt_close($scrStmt);
}

// A draft with zero screenshots was never really started — most often it's
// leftover from a previous visit that was abandoned before uploading
// anything. Only a draft that already has proof attached represents a
// genuinely in-progress submission worth continuing (mode/note/screenshots
// resume from it). The row itself is still reused (via currentSubmissionId
// in JS) so uploading doesn't create yet another orphan draft either way.
$hasResumableDraft = $draftSubmission && !empty($draftScreenshots);

$today = date("Y-m-d");
$minDate = date("Y-m-d", strtotime("-2 days"));

// When arriving from add-purchase-order.php (order total exceeds available
// balance), prefill the amount with the shortfall and remember to bounce
// the TP back to the PO page — with their cart already restored there via
// stash-po-draft.php — once this submission is made. ($returnToPo and
// $returnToPoType/$productType were already resolved above, before the
// balance query needed them.)
$prefillAmount = $returnToPo ? (float)($_GET['amount'] ?? 0) : 0;

// Amount and UTR/reference specifically must NOT resume from a draft that
// originated on a PO redirect (source='po') unless the *current* visit is
// also that same PO-return flow — a PO's excess amount has nothing to do
// with an unrelated later direct visit, even if the TP did upload a
// screenshot for it before abandoning. A 'direct'-sourced draft's amount is
// always safe to resume, since it was never tied to any specific order.
$canResumeAmount = $hasResumableDraft && ($draftSubmission['source'] !== 'po' || $returnToPo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo $title;?> | Femi9</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <style>
        .apo-balance-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); border-radius: 14px; padding: 18px 22px;
            display: flex; align-items: center; gap: 14px; color: #fff; margin-bottom: 18px;
        }
        .apo-balance-card i { font-size: 32px; opacity: .9; }
        .apo-balance-card .label { font-size: 12.5px; opacity: .85; }
        .apo-balance-card .value { font-size: 24px; font-weight: 700; }

        .apo-card { background: #fff; border-radius: 12px; padding: 18px 20px; margin-bottom: 16px; border: 1px solid #eef0f2; }
        .apo-card-title { font-size: 14.5px; font-weight: 700; color: #374151; margin-bottom: 12px; display: flex; align-items: center; gap: 8px; }
        .apo-card-title i { font-size: 18px; color: #667eea; }

        /* Same card-choice look as add-purchase-order.php's "What kind of
           order is this?" screen — the actual radio stays functional
           (switchProductType() still fires on change) but visually hidden,
           with the label itself styled and highlighted as the clickable card. */
        .apo-type-choice { display: flex; gap: 20px; flex-wrap: wrap; }
        .apo-type-card {
            flex: 1; min-width: 200px; background: #fff; border: 2px solid #e5e7eb; border-radius: 14px;
            padding: 22px 18px; text-align: center; cursor: pointer; transition: all .2s; display: block;
        }
        .apo-type-card:hover { border-color: #a5b4fc; box-shadow: 0 4px 16px rgba(102,126,234,.12); }
        .apo-type-card.selected { border-color: #667eea; background: #f5f6ff; box-shadow: 0 4px 16px rgba(102,126,234,.18); }
        .apo-type-card input[type="radio"] { position: absolute; opacity: 0; width: 0; height: 0; }
        .apo-type-card .material-icons-outlined { font-size: 34px; color: #667eea; margin-bottom: 8px; }
        .apo-type-card .name { font-size: 16px; font-weight: 700; color: #1f2937; }
        .apo-type-card .desc { font-size: 12px; color: #6b7280; margin-top: 3px; }

        .apo-info-row { display: flex; flex-wrap: wrap; gap: 14px; }
        .apo-info-chip { background: #f8fafc; border-radius: 8px; padding: 8px 14px; min-width: 160px; }
        .apo-info-chip label { display: block; font-size: 11px; color: #94a3b8; text-transform: uppercase; letter-spacing: .3px; margin-bottom: 2px; }
        .apo-info-chip .value { font-size: 13.5px; font-weight: 600; color: #1f2937; }

        .apo-screenshot-card {
            background: #fff; border: 1px solid #f1f5f9; border-radius: 10px; padding: 12px 14px;
            display: flex; align-items: center; gap: 12px; margin-bottom: 10px;
        }
        .apo-screenshot-card .thumb { width: 48px; height: 48px; border-radius: 8px; object-fit: cover; border: 1px solid #e5e7eb; flex-shrink: 0; }
        .apo-screenshot-card .thumb-placeholder {
            width: 48px; height: 48px; border-radius: 8px; background: #f3f4f6; flex-shrink: 0;
            display: flex; align-items: center; justify-content: center; color: #9ca3af;
        }
        .apo-screenshot-card .details { flex: 1; min-width: 0; font-size: 12.5px; color: #4b5563; }
        .apo-status-pill { padding: 3px 10px; border-radius: 20px; font-size: 10.5px; font-weight: 700; letter-spacing: .3px; text-transform: uppercase; }
        .apo-status-pill.accepted { background: #d1fae5; color: #065f46; }
        .apo-status-pill.rejected { background: #fee2e2; color: #991b1b; }
        .apo-status-pill.pending  { background: #fef3c7; color: #92400e; }
        .apo-remove-chip {
            border: none; background: #fee2e2; color: #991b1b; font-size: 11px; font-weight: 600;
            padding: 5px 12px; border-radius: 20px; cursor: pointer; flex-shrink: 0;
        }

        .apo-upload-row { background: #fff; border: 1px dashed #d1d5db; border-radius: 10px; padding: 14px; }

        .btn-submit-po {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); border: none; color: #fff;
            font-weight: 600; padding: 11px 26px; border-radius: 10px; font-size: 14.5px; transition: all .2s;
        }
        .btn-submit-po:hover { transform: translateY(-1px); box-shadow: 0 4px 14px rgba(102,126,234,.4); color: #fff; }
        .btn-submit-po:disabled { opacity: .6; cursor: not-allowed; transform: none; box-shadow: none; }
        .btn-secondary-sm {
            background: #667eea; border: none; color: #fff; font-weight: 600; font-size: 13px;
            padding: 7px 16px; border-radius: 8px;
        }
    </style>
</head>
<body>
    <div class="app align-content-stretch d-flex flex-wrap">
        <div class="app-sidebar">
            <?php include("logo.php");?>
            <?php include("femi_menu.php");?>
        </div>
        <div class="app-container">
            <?php include("app-header.php");?>
            <div class="app-content">
                <div class="content-wrapper">
                    <div class="container-fluid">

                        <div class="row">
                            <div class="col d-flex align-items-center justify-content-between flex-wrap" style="gap:10px;">
                                <div class="page-description">
                                    <h1 style="margin:0;"><?php echo $title;?></h1>
                                </div>
                                <a href="manage-advance-payments.php" class="btn-secondary-sm" style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;">
                                    <i class="material-icons" style="font-size:17px;">list_alt</i> My Advance Payments
                                </a>
                            </div>
                        </div>
                        <br/>

                        <?php if ($returnToPo): ?>
                        <div class="apo-card" style="background:#eff6ff;border-color:#bfdbfe;">
                            <div class="apo-card-title" style="margin-bottom:6px;"><i class="material-icons-outlined">info</i>Continuing Your Purchase Order</div>
                            <div style="font-size:13.5px;color:#1e3a8a;">
                                Your order total exceeds your available advance balance<?php if ($prefillAmount > 0): ?> by &#8377;<?=inr_format($prefillAmount, 2)?><?php endif; ?>.
                                Submit this payment for review and you'll be sent straight back to finish your order — your cart is saved.
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if (!$returnToPo && !$hasResumableDraft): ?>
                        <div class="apo-card">
                            <div class="apo-card-title"><i class="material-icons-outlined">inventory_2</i>Product Type</div>
                            <div class="apo-type-choice">
                                <label class="apo-type-card <?=$productType === 'napkin' ? 'selected' : ''?>" style="position:relative;">
                                    <input type="radio" name="type_choice_display" value="napkin" <?=$productType === 'napkin' ? 'checked' : ''?> onchange="switchProductType('napkin')">
                                    <i class="material-icons-outlined">inventory_2</i>
                                    <div class="name">Napkin</div>
                                    <div class="desc">Femi9 Sanitary Napkin products</div>
                                </label>
                                <label class="apo-type-card <?=$productType === 'diaper' ? 'selected' : ''?>" style="position:relative;">
                                    <input type="radio" name="type_choice_display" value="diaper" <?=$productType === 'diaper' ? 'checked' : ''?> onchange="switchProductType('diaper')">
                                    <i class="material-icons-outlined">inventory_2</i>
                                    <div class="name">Lumi Diaper</div>
                                    <div class="desc">Lumi Baby Diaper products</div>
                                </label>
                            </div>
                            <small class="text-muted d-block mt-2">Napkin and Diaper advance balances are tracked separately — this payment funds only the selected wallet.</small>
                        </div>
                        <?php else: ?>
                        <div class="apo-card" style="background:#f8fafc;">
                            <div style="font-size:12.5px;color:#6b7280;">
                                <i class="material-icons-outlined" style="font-size:15px;vertical-align:-2px;">inventory_2</i>
                                Product type: <strong><?=$productType === 'diaper' ? 'Lumi Diaper' : 'Napkin'?></strong>
                                <?=$returnToPo ? '— matches the order you\'re continuing.' : '— you already have an unfinished draft for this type; finish or clear it before switching.'?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if (!$hasResumableDraft): ?>
                        <div class="apo-card">
                            <div class="apo-card-title"><i class="material-icons-outlined">alt_route</i>Submit To</div>
                            <div class="row g-2">
                                <div class="<?=$assignedSs !== null ? 'col-md-4' : 'col-md-6'?>">
                                    <label class="d-flex align-items-center gap-2" style="border:2px solid <?=$sourceType === 'company' ? '#667eea' : '#e5e7eb'?>;border-radius:10px;padding:12px 14px;cursor:pointer;<?=$sourceType === 'company' ? 'background:#f5f6ff;font-weight:700;' : ''?>">
                                        <input type="radio" name="approver_choice_display" value="company" <?=$sourceType === 'company' ? 'checked' : ''?> onchange="switchSourceType('company')"> Company
                                    </label>
                                </div>
                                <div class="<?=$assignedSs !== null ? 'col-md-4' : 'col-md-6'?>">
                                    <label class="d-flex align-items-center gap-2" style="border:2px solid <?=$sourceType === 'channel_partner' ? '#667eea' : '#e5e7eb'?>;border-radius:10px;padding:12px 14px;cursor:pointer;<?=$sourceType === 'channel_partner' ? 'background:#f5f6ff;font-weight:700;' : ''?>">
                                        <input type="radio" name="approver_choice_display" value="channel_partner" <?=$sourceType === 'channel_partner' ? 'checked' : ''?> onchange="switchSourceType('channel_partner')"> Channel Partner
                                    </label>
                                </div>
                                <?php if ($assignedSs !== null): ?>
                                <div class="col-md-4">
                                    <label class="d-flex align-items-center gap-2" style="border:2px solid <?=$sourceType === 'ss' ? '#667eea' : '#e5e7eb'?>;border-radius:10px;padding:12px 14px;cursor:pointer;<?=$sourceType === 'ss' ? 'background:#f5f6ff;font-weight:700;' : ''?>">
                                        <input type="radio" name="approver_choice_display" value="ss" <?=$sourceType === 'ss' ? 'checked' : ''?> onchange="switchSourceType('ss')"> <?=htmlspecialchars($assignedSs['name'])?> (Super Stockist)
                                    </label>
                                </div>
                                <?php endif; ?>
                            </div>

                            <?php if ($sourceType === 'channel_partner'): ?>
                            <?php
                                // Resolve + show each Division's own Channel Partner right in the
                                // dropdown itself — user-requested ("division aprm channel parnter
                                // name also kattura mathiri") so the TP can see who they're actually
                                // submitting this payment for before picking.
                                $selectedDivisionCp = null;
                                foreach ($ownDivisions as &$d) {
                                    $d['cp'] = tpResolveCpForDivision($db_conn, $d['id']);
                                    if ($d['id'] === $selectedDivisionId) { $selectedDivisionCp = $d['cp']; }
                                }
                                unset($d);
                            ?>
                            <div class="row g-2 mt-1">
                                <div class="col-md-6">
                                    <label class="form-label">Division (your own Firkas)</label>
                                    <select id="cp_division_select" class="form-control" onchange="pickDivision(this.value)">
                                        <option value="">Select Division</option>
                                        <?php foreach ($ownDivisions as $d): ?>
                                        <option value="<?=$d['id']?>" <?=$selectedDivisionId === $d['id'] ? 'selected' : ''?>>
                                            <?=htmlspecialchars($d['name'])?> &mdash; <?=$d['cp'] ? htmlspecialchars($d['cp']['name']) : 'No Channel Partner assigned'?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (empty($ownDivisions)): ?>
                                    <small class="text-muted">No Division found among your assigned Firkas.</small>
                                    <?php elseif ($selectedDivisionId > 0): ?>
                                    <small class="text-muted d-block mt-1">
                                        Channel Partner: <strong><?=$selectedDivisionCp ? htmlspecialchars($selectedDivisionCp['name']) : 'None assigned to this Division'?></strong>
                                    </small>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endif; ?>

                            <small class="text-muted d-block mt-2">
                                Channel Partner only decides who this payment is <em>for</em> — every submission is still reviewed and verified the same way as a Company payment.
                            </small>
                        </div>
                        <?php else: ?>
                        <div class="apo-card" style="background:#f8fafc;">
                            <div style="font-size:12.5px;color:#6b7280;">
                                <i class="material-icons-outlined" style="font-size:15px;vertical-align:-2px;">alt_route</i>
                                Submitting to: <strong>
                                <?php if ($sourceType === 'ss'): ?>
                                    <?=htmlspecialchars($assignedSs['name'] ?? 'Super Stockist')?> (Super Stockist)
                                <?php elseif ($sourceType === 'channel_partner'): ?>
                                    Channel Partner
                                <?php else: ?>
                                    Company
                                <?php endif; ?>
                                </strong>
                                — you already have an unfinished draft for this approver; finish or clear it before switching.
                            </div>
                        </div>
                        <?php endif; ?>

                        <form id="advApproverForm" method="get" style="display:none;">
                            <input type="hidden" name="approver" id="approver_switch_input" value="<?=htmlspecialchars($defaultApprover['type'])?>">
                            <input type="hidden" name="source_type" id="source_type_switch_input" value="<?=htmlspecialchars($sourceType)?>">
                            <input type="hidden" name="division_id" id="division_id_switch_input" value="<?=htmlspecialchars((string)$selectedDivisionId)?>">
                            <input type="hidden" name="type" id="type_switch_input" value="<?=htmlspecialchars($productType)?>">
                            <?php if ($returnToPo): ?><input type="hidden" name="return_to" value="po"><?php endif; ?>
                            <?php if ($prefillAmount > 0): ?><input type="hidden" name="amount" value="<?=htmlspecialchars((string)$prefillAmount)?>"><?php endif; ?>
                        </form>

                        <div class="apo-balance-card">
                            <i class="material-icons-outlined">account_balance_wallet</i>
                            <div>
                                <div class="label">Available Advance Balance</div>
                                <div class="value">&#8377;<?=inr_format($advBalance, 2)?></div>
                            </div>
                        </div>

                        <div class="apo-card">
                            <div class="apo-card-title"><i class="material-icons-outlined">badge</i>Territory Partner Details</div>
                            <div class="apo-info-row">
                                <div class="apo-info-chip">
                                    <label>Territory Partner</label>
                                    <div class="value"><?=htmlspecialchars($Login_user_name)?></div>
                                </div>
                                <div class="apo-info-chip">
                                    <label>TP Code</label>
                                    <div class="value"><?=htmlspecialchars($Login_user_tp_id)?></div>
                                </div>
                                <div class="apo-info-chip">
                                    <label>Mobile</label>
                                    <div class="value"><?=htmlspecialchars($Login_user_mobile)?></div>
                                </div>
                            </div>
                        </div>

                        <div class="apo-card">
                            <div class="apo-card-title"><i class="material-icons-outlined">receipt_long</i>1. Upload Payment Screenshot</div>
                            <div style="font-size:12.5px;color:#6b7280;margin-bottom:14px;margin-top:-6px;">
                                Upload your payment screenshot first — the amount and UTR/reference number below will be
                                read automatically from it. You can still review and correct them before submitting.
                            </div>

                            <div class="row g-2 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label">Payment Date</label>
                                    <input type="date" id="adv_payment_date" class="form-control" value="<?=htmlspecialchars(($hasResumableDraft ? $draftSubmission['payment_date'] : null) ?? $today)?>" min="<?=$minDate?>" max="<?=$today?>">
                                    <small class="text-muted">Up to 2 days back only.</small>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Payment Mode</label>
                                    <select id="adv_payment_mode" class="form-control">
                                        <option value="">Select</option>
                                        <?php foreach (['UPI','NEFT','RTGS','IMPS','Bank Transfer','Cash','Cheque','Demand Draft','Other'] as $mode): ?>
                                        <option value="<?=$mode?>" <?=($hasResumableDraft && $draftSubmission['payment_mode'] === $mode) ? 'selected' : ''?>><?=$mode?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div id="advScreenshotList"></div>

                            <div class="apo-upload-row" id="advScreenshotUploadRow">
                                <input type="file" id="adv_screenshot_file" accept="image/*,.heic,.heif" class="form-control d-inline-block mb-2" style="max-width:320px;">
                                <button type="button" class="btn btn-secondary btn-sm" id="advScreenshotUploadBtn" onclick="uploadAdvanceScreenshot()">Upload</button>
                                <small class="text-muted d-block mt-1">Max file size: 10 MB per image, up to 5 images. Each screenshot is verified individually.</small>
                                <div id="advScreenshotStatus" class="mt-1" style="font-size:12.5px;"></div>
                            </div>
                        </div>

                        <div class="apo-card">
                            <div class="apo-card-title"><i class="material-icons-outlined">payments</i>2. Confirm Payment Details</div>

                            <div class="row g-2 mb-2">
                                <div class="col-md-6">
                                    <label class="form-label">Amount Paid <span id="advAmountAutoTag" style="display:none;font-size:10.5px;font-weight:700;color:#0ea5e9;background:#e0f2fe;padding:1px 7px;border-radius:10px;margin-left:4px;">Auto-filled</span></label>
                                    <?php
                                    $amountValue = $canResumeAmount
                                        ? $draftSubmission['amount']
                                        : ($prefillAmount > 0 ? number_format($prefillAmount, 2, '.', '') : '');
                                    ?>
                                    <input type="number" min="0" step="0.01" id="adv_amount" class="form-control" placeholder="Detected automatically from your screenshot" value="<?=htmlspecialchars($amountValue)?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">UTR / Reference Number <span id="advRefAutoTag" style="display:none;font-size:10.5px;font-weight:700;color:#0ea5e9;background:#e0f2fe;padding:1px 7px;border-radius:10px;margin-left:4px;">Auto-filled</span></label>
                                    <input type="text" id="adv_reference" class="form-control" placeholder="Detected automatically from your screenshot" value="<?=$canResumeAmount ? htmlspecialchars($draftSubmission['reference_number']) : ''?>">
                                </div>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-md-12">
                                    <label class="form-label">Note (optional)</label>
                                    <input type="text" id="adv_note" class="form-control" maxlength="500" placeholder="Any additional note for the reviewer" value="<?=$hasResumableDraft ? htmlspecialchars($draftSubmission['note'] ?? '') : ''?>">
                                </div>
                            </div>

                            <div id="advReadyNote" style="display:none;font-size:12.5px;color:#065f46;margin-top:4px;">
                                <i class="material-icons-outlined" style="font-size:14px;vertical-align:middle;">check_circle</i>
                                At least one screenshot has been uploaded — you can submit for review.
                            </div>

                            <button type="button" id="advSubmitBtn" class="btn-submit-po mt-3" onclick="submitAdvancePayment();" disabled>
                                <i class="material-icons" style="vertical-align:middle;font-size:18px;">send</i> Submit Payment
                            </button>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/heic2any/dist/heic2any.min.js"></script>

    <script>
    var currentApprover = <?=json_encode($defaultApprover['type'])?>;
    var currentSourceType = <?=json_encode($sourceType)?>;
    var currentDivisionId = <?=json_encode($selectedDivisionId ?: null)?>;
    var currentProductType = <?=json_encode($productType)?>;

    // Re-submitting the page as a GET with ?source_type=…&approver=… is the
    // simplest way to get a freshly-scoped balance for the newly chosen pool
    // — same pattern as switching status_filter on the list pages elsewhere
    // in this codebase, just applied to a radio instead of a dropdown.
    // Channel Partner stays approver=company underneath (same review/
    // verification path as a plain Company payment) — only source_type and
    // division_id change. Super Stockist (when shown at all) is this TP's
    // own pre-assigned SS — same pre-existing concept as before, no free pick.
    function switchSourceType(sourceType) {
        document.getElementById('source_type_switch_input').value = sourceType;
        document.getElementById('approver_switch_input').value = sourceType === 'ss' ? 'ss' : 'company';
        document.getElementById('advApproverForm').submit();
    }

    function pickDivision(divisionId) {
        document.getElementById('division_id_switch_input').value = divisionId;
        document.getElementById('advApproverForm').submit();
    }

    function switchProductType(type) {
        document.getElementById('type_switch_input').value = type;
        document.getElementById('advApproverForm').submit();
    }

    var MAX_SCREENSHOT_BYTES = 10 * 1024 * 1024;
    var MAX_SCREENSHOTS = 5;
    var returnToPo = <?=json_encode($returnToPo)?>;
    var currentSubmissionId = <?=$draftSubmission ? (int)$draftSubmission['id'] : 'null'?>;
    var advScreenshots = <?=json_encode(array_map(function($s) {
        return [
            'id' => (int)$s['id'],
            'status' => $s['status'],
            'detected_amount' => $s['detected_amount'] !== null ? (float)$s['detected_amount'] : null,
            'reference_number' => $s['reference_number'],
            'reason' => $s['rejection_reason'],
            'file_url' => 'advance_payment_screenshots/' . $s['file_path'],
        ];
    }, $draftScreenshots))?>;

    function statusBadge(status) {
        if (status === 'accepted') return '<span class="apo-status-pill accepted">Accepted</span>';
        if (status === 'rejected') return '<span class="apo-status-pill rejected">Rejected</span>';
        // Automatic verification has already finished by the time this
        // status shows — "Pending Review" reads like the upload itself is
        // still in progress, so say explicitly that it's now waiting on a
        // person, not stuck.
        return '<span class="apo-status-pill pending">Awaiting Company Review</span>';
    }

    function renderAdvScreenshotList() {
        var list = document.getElementById('advScreenshotList');
        list.innerHTML = '';
        advScreenshots.forEach(function(s) {
            var detail = '';
            if (s.status === 'accepted') {
                detail = 'Amount: ₹' + s.detected_amount.toFixed(2) + ', Ref: ' + s.reference_number;
            } else if (s.reason) {
                detail = s.reason;
            }
            var isHeic = s.file_url && /\.hei[cf]$/i.test(s.file_url);
            var thumbHtml = '<div class="thumb-placeholder"><i class="material-icons-outlined" style="font-size:20px;">image</i></div>';
            if (s.file_url && !isHeic) {
                thumbHtml = '<a href="' + s.file_url + '" target="_blank"><img class="thumb" src="' + s.file_url + '"></a>';
            } else if (s.file_url && isHeic) {
                thumbHtml = '<a href="' + s.file_url + '" target="_blank" class="thumb-placeholder" title="Download HEIC"><i class="material-icons-outlined" style="font-size:20px;">description</i></a>';
            }

            var card = document.createElement('div');
            card.className = 'apo-screenshot-card';
            card.innerHTML =
                thumbHtml +
                '<div class="details">' + statusBadge(s.status) + '<div class="mt-1">' + detail + '</div></div>' +
                '<button type="button" class="apo-remove-chip" onclick="removeAdvanceScreenshot(' + s.id + ')">Remove</button>';
            list.appendChild(card);
        });

        document.getElementById('advReadyNote').style.display = advScreenshots.length > 0 ? '' : 'none';
        document.getElementById('advSubmitBtn').disabled = advScreenshots.length === 0;

        var uploadRow = document.getElementById('advScreenshotUploadRow');
        uploadRow.style.display = advScreenshots.length >= MAX_SCREENSHOTS ? 'none' : '';
    }

    function isHeicFile(file) {
        var name = (file.name || '').toLowerCase();
        var type = (file.type || '').toLowerCase();
        return type === 'image/heic' || type === 'image/heif' ||
            name.endsWith('.heic') || name.endsWith('.heif');
    }

    function nativeHeicToJpeg(file) {
        if (typeof createImageBitmap !== 'function') return Promise.reject(new Error('createImageBitmap unsupported'));
        return createImageBitmap(file).then(function(bitmap) {
            var canvas = document.createElement('canvas');
            canvas.width = bitmap.width;
            canvas.height = bitmap.height;
            canvas.getContext('2d').drawImage(bitmap, 0, 0);
            return new Promise(function(resolve, reject) {
                canvas.toBlob(function(blob) {
                    if (blob) resolve(blob); else reject(new Error('canvas export failed'));
                }, 'image/jpeg', 0.9);
            });
        });
    }

    // Only what can't be read from the screenshot itself needs to be picked
    // before uploading — amount and UTR/reference get auto-filled from the
    // detected result instead of being required up front.
    function validateBeforeUpload() {
        var mode = document.getElementById('adv_payment_mode').value;
        var date = document.getElementById('adv_payment_date').value;

        if (!date) { alert('Select a payment date.'); return false; }
        if (!mode) { alert('Select a payment mode.'); return false; }
        if (currentSourceType === 'channel_partner' && !currentDivisionId) { alert('Select a Division first.'); return false; }
        return true;
    }

    // Full check before actually submitting the draft for review — by this
    // point amount/reference should be filled (auto or manually).
    function validateAdvanceForm() {
        var amount = parseFloat(document.getElementById('adv_amount').value);
        var mode = document.getElementById('adv_payment_mode').value;
        var reference = document.getElementById('adv_reference').value.trim();
        var date = document.getElementById('adv_payment_date').value;

        if (!date) { alert('Select a payment date.'); return false; }
        if (!amount || amount <= 0) { alert('Enter a valid amount.'); return false; }
        if (!mode) { alert('Select a payment mode.'); return false; }
        if (!reference) { alert('Enter the UTR / reference number.'); return false; }
        return true;
    }

    function uploadAdvanceScreenshot() {
        var input = document.getElementById('adv_screenshot_file');
        var statusEl = document.getElementById('advScreenshotStatus');
        statusEl.textContent = '';

        if (advScreenshots.length >= MAX_SCREENSHOTS) {
            alert('You can upload a maximum of ' + MAX_SCREENSHOTS + ' screenshots.');
            return;
        }
        if (!validateBeforeUpload()) return;

        var file = input.files[0];
        if (!file) { alert('Choose an image first.'); return; }
        var heic = isHeicFile(file);
        if (!heic && !file.type.startsWith('image/')) { alert('Please select an image file.'); return; }
        if (file.size > MAX_SCREENSHOT_BYTES) { alert('Image is too large. Maximum allowed size is 10 MB.'); return; }

        if (heic) {
            statusEl.textContent = 'Converting HEIC image…';
            var jpegName = file.name.replace(/\.(heic|heif)$/i, '.jpg');

            nativeHeicToJpeg(file)
                .catch(function(nativeErr) {
                    console.warn('Native HEIC decode unavailable, trying heic2any:', nativeErr);
                    return heic2any({ blob: file, toType: 'image/jpeg', quality: 0.9 })
                        .then(function(converted) {
                            return Array.isArray(converted) ? converted[0] : converted;
                        });
                })
                .then(function(jpegBlob) {
                    sendAdvanceScreenshot(jpegBlob, jpegName);
                })
                .catch(function(err) {
                    console.error('HEIC conversion failed:', err);
                    var reason = (err && err.message) ? err.message : String(err);
                    if (confirm('Could not auto-convert this HEIC image (' + reason + ').\n\n' +
                        'Upload the original file anyway for manual review by the company? ' +
                        '(Or press Cancel to try a JPG/PNG instead.)')) {
                        sendAdvanceScreenshot(file, file.name);
                    } else {
                        statusEl.textContent = 'Please try a JPG/PNG instead.';
                    }
                });
            return;
        }

        sendAdvanceScreenshot(file, file.name);
    }

    // Fills Amount / UTR from whatever the just-uploaded screenshot detected
    // — only into fields the TP hasn't already typed into themselves, so a
    // second screenshot upload never silently overwrites a value they
    // already reviewed/corrected. Rejected screenshots never carry a
    // trustworthy amount/reference, so they're skipped entirely.
    function autoFillFromScreenshot(screenshot) {
        if (screenshot.status === 'rejected') return;

        var amountEl = document.getElementById('adv_amount');
        var refEl = document.getElementById('adv_reference');

        if (screenshot.detected_amount !== null && screenshot.detected_amount !== undefined && !amountEl.value.trim()) {
            amountEl.value = parseFloat(screenshot.detected_amount).toFixed(2);
            document.getElementById('advAmountAutoTag').style.display = '';
        }
        if (screenshot.reference_number && !refEl.value.trim()) {
            refEl.value = screenshot.reference_number;
            document.getElementById('advRefAutoTag').style.display = '';
        }
    }

    // Auto-filled fields are meant to be reviewed, not treated as locked —
    // once the TP actually edits one by hand, drop the "Auto-filled" tag so
    // it doesn't keep claiming credit for a value they've since changed.
    document.addEventListener('DOMContentLoaded', function() {
        document.getElementById('adv_amount').addEventListener('input', function() {
            document.getElementById('advAmountAutoTag').style.display = 'none';
        });
        document.getElementById('adv_reference').addEventListener('input', function() {
            document.getElementById('advRefAutoTag').style.display = 'none';
        });
    });

    function sendAdvanceScreenshot(fileOrBlob, filename) {
        var input = document.getElementById('adv_screenshot_file');
        var statusEl = document.getElementById('advScreenshotStatus');
        var btn = document.getElementById('advScreenshotUploadBtn');
        btn.disabled = true;
        statusEl.textContent = 'Uploading and verifying…';

        var formData = new FormData();
        formData.append('screenshot', fileOrBlob, filename);
        formData.append('amount', document.getElementById('adv_amount').value);
        formData.append('payment_date', document.getElementById('adv_payment_date').value);
        formData.append('payment_mode', document.getElementById('adv_payment_mode').value);
        formData.append('reference_number', document.getElementById('adv_reference').value.trim());
        formData.append('note', document.getElementById('adv_note').value.trim());
        if (currentSubmissionId) formData.append('submission_id', currentSubmissionId);
        if (returnToPo) formData.append('source', 'po');
        formData.append('approver_type', currentApprover);
        formData.append('source_type', currentSourceType);
        if (currentSourceType === 'channel_partner' && currentDivisionId) formData.append('division_id', currentDivisionId);
        formData.append('product_type', currentProductType);

        fetch('upload-advance-payment-screenshot.php', { method: 'POST', body: formData })
            .then(function(r) {
                return r.text().then(function(text) {
                    try {
                        return JSON.parse(text);
                    } catch (parseErr) {
                        console.error('Upload response was not valid JSON:', text);
                        throw new Error('bad_response');
                    }
                });
            })
            .then(function(data) {
                btn.disabled = false;
                if (!data.success) {
                    statusEl.textContent = data.message || 'Upload failed.';
                    return;
                }
                currentSubmissionId = data.submission_id;
                advScreenshots.push(data.screenshot);
                input.value = '';
                statusEl.textContent = '';
                autoFillFromScreenshot(data.screenshot);
                renderAdvScreenshotList();
            })
            .catch(function(err) {
                btn.disabled = false;
                statusEl.textContent = (err && err.message === 'bad_response')
                    ? 'Upload could not be verified automatically — please try again.'
                    : 'Upload failed — please check your connection and try again.';
            });
    }

    function removeAdvanceScreenshot(id) {
        fetch('remove-advance-payment-screenshot.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'screenshot_id=' + encodeURIComponent(id)
        })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success) { alert(data.message || 'Could not remove screenshot.'); return; }
                advScreenshots = advScreenshots.filter(function(s) { return s.id !== id; });
                renderAdvScreenshotList();
            })
            .catch(function() { alert('Could not remove screenshot — please check your connection.'); });
    }

    function submitAdvancePayment() {
        if (!currentSubmissionId || advScreenshots.length === 0) {
            alert('Upload at least one payment screenshot before submitting.');
            return;
        }
        if (!confirm('Submit this advance payment for review?')) return;

        var btn = document.getElementById('advSubmitBtn');
        btn.disabled = true;

        fetch('submit-advance-payment.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'submission_id=' + encodeURIComponent(currentSubmissionId)
        })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success) {
                    alert(data.message || 'Could not submit.');
                    btn.disabled = false;
                    return;
                }
                // Sent here from the PO page (excess over balance) — the
                // cart/delivery draft is still saved server-side, so bounce
                // straight back instead of the normal "My Advance Payments" list.
                window.location.href = returnToPo ? 'add-purchase-order.php?type=<?=urlencode($returnToPoType)?>' : 'manage-advance-payments.php';
            })
            .catch(function() {
                alert('Could not reach the server — please try again.');
                btn.disabled = false;
            });
    }

    $(function() {
        renderAdvScreenshotList();
    });
    </script>
</body>
</html>

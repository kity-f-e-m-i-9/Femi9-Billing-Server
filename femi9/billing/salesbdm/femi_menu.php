<?php
// This file is now included from two different folders: normally from
// salesbdm/ itself, but also from company/'s shared Territory Partner pages
// (see company/add-territory-partner.php etc.) when a BDM session is using
// them — the sidebar should look identical either way. Relative links below
// need a different prefix depending on which folder is actually serving the
// current request, so both link groups resolve correctly from either origin.
$_inCompanyFolder = (strpos($_SERVER['SCRIPT_NAME'], '/company/') !== false);
$_bdmBase = $_inCompanyFolder ? '../salesbdm/' : '';
$_companyBase = $_inCompanyFolder ? '' : '../company/';

// Role-based sidebar visibility (shared/PortalRolePermissions.php), same
// system as territory-partner/femi_menu.php's tpMenuCan(). Only covers this
// file's own salesbdm/-hosted links (dashboard, KPI, reports, etc.) — the
// Territory Partner / Channel Partner / District Manager sub-menu links
// above point at shared company/ pages already gated by
// company/include/PermissionCheck.php's own salesbdm special-case, so those
// are deliberately left out of this system (not wrapped in bdmMenuCan()).
// $Login_user_IDvl is set correctly on every path this file is included
// from (salesbdm/checksession.php's own login, its read-only company bridge,
// and company/checksession.php's separate bdm-bridge section), so it's used
// here instead of a session var.
require_once __DIR__ . '/../shared/PortalRolePermissions.php';
function bdmMenuCan(string $pageKey): bool {
    global $db_conn, $Login_user_IDvl;
    $id = (int) ($Login_user_IDvl ?? 0);
    if ($id <= 0) { return true; }
    return hasPortalPageAccess($db_conn, 'salesbdm', $id, $pageKey, 'view');
}

// "Our Team" only shows for a BDM who actually has someone reporting to
// them (e.g. a Chief BDM) — a plain individual-contributor BDM has no team
// to view, so the link (and the page itself, my-team.php guards it too)
// stays hidden for them.
$_hasReports = false;
if (!empty($salesBdmID)) {
    $_repChk = $db_conn->query("SELECT 1 FROM sales_bdm_staff WHERE manager_id = " . (int)$salesBdmID . " LIMIT 1");
    $_hasReports = $_repChk && $_repChk->num_rows > 0;
}

// "Shop Invoice Permission Requests" only shows for a BDM Company has
// separately marked eligible (see shared/TpShopInvoiceActionRequest.php) —
// a BDM without this flag never sees the review queue at all. Also hidden
// entirely while Company is viewing this BDM's dashboard read-only (see
// checksession.php's $_companyBridgeView) — that bridge is explicitly
// read-only and this page can Approve/Reject (a write), plus Company
// already has its own separate review page for this. Without this check,
// clicking it from a bridged dashboard also just bounced to a logged-out
// page, since this page isn't on checksession.php's bridge allowlist.
$_shopInvoiceReqEligible = false;
if (!empty($salesBdmID) && empty($_companyBridgeView)) {
    require_once __DIR__ . '/../shared/TpShopInvoiceActionRequest.php';
    $_shopInvoiceReqEligible = tpIsBdmEligibleForShopInvoiceRequests($db_conn, (int)$salesBdmID);
}
?>
<div class="app-menu">

<style>
/* Safety net so the sidebar always looks right even if the shared
   stylesheet/font cache is stale for this new folder — duplicates the key
   framework rules (icon font, spacing, hover) as literal, unmissable CSS. */
.app-menu .accordion-menu { margin: 0; padding: 0; }
.app-menu .accordion-menu > li { list-style: none; }
.app-menu .accordion-menu > li > a {
    display: flex; align-items: center; gap: 10px;
    text-decoration: none; color: #40475c; font-size: 14px;
    margin: 3px 15px; padding: 12px 15px; border-radius: 6px; line-height: 20px;
    transition: background .15s ease-in-out;
}
.app-menu .accordion-menu > li > a:hover { background: #f5f7fa; }
.app-menu .accordion-menu .material-icons-two-tone,
.app-menu .accordion-menu .material-icons {
    font-family: 'Material Icons Two Tone', 'Material Icons', sans-serif !important;
    font-size: 20px; flex-shrink: 0; color: #667eea;
}
.app-menu .accordion-menu .has-sub-menu {
    margin-left: auto; font-size: 19px; color: #6d7b91;
    font-family: 'Material Icons', sans-serif !important;
}
.app-menu .accordion-menu .sub-menu {
    margin: 6px 15px 10px 30px; padding: 8px 0; border-radius: 10px;
    background: #f5f7fa; list-style: none;
}
.app-menu .accordion-menu .sub-menu li a {
    display: block; padding: 8px 20px; font-size: 13px; color: #40475c; text-decoration: none;
}
.app-menu .accordion-menu .sub-menu li a:hover { color: #667eea; }
</style>

<ul class="accordion-menu">
    <?php if (bdmMenuCan('dashboard')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>dashboard"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('kpi')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>salesbdm-kpi"><i class="material-icons-two-tone">star_rate</i>KPI</a>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('tp_purchase_order')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>tp-purchase-order"><i class="material-icons-two-tone">receipt_long</i>TP Purchase Order</a>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('tp_advance_payment_report')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>tp-advance-payment-report"><i class="material-icons-two-tone">payments</i>TP Advance Payment Report</a>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('tp_active_status_check')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>tp-active-status-check"><i class="material-icons-two-tone">fact_check</i>Active TP Status Check</a>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('reward_points_tp')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>reward-points-tp"><i class="material-icons-two-tone">analytics</i>Reward Points: TPs</a>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('pending_amount')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>pending-amount"><i class="material-icons-two-tone">account_balance_wallet</i>Pending Amount</a>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('dashboard_crm')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>dashboard-crm"><i class="material-icons-two-tone">insights</i>CRM Dashboard</a>
    </li>
    <?php endif; ?>

    <?php if ($_hasReports && (bdmMenuCan('my_team_tree') || bdmMenuCan('my_team_report'))): ?>
    <li>
        <a href=""><i class="material-icons-two-tone">groups</i>Our Team
            <i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
        <ul class="sub-menu">
            <?php if (bdmMenuCan('my_team_tree')): ?><li><a href="<?php echo $_bdmBase; ?>my-team">Tree View</a></li><?php endif; ?>
            <?php if (bdmMenuCan('my_team_report')): ?><li><a href="<?php echo $_bdmBase; ?>my-team-report">Our Team Report</a></li><?php endif; ?>
        </ul>
    </li>
    <?php endif; ?>

    <li>
        <a href=""><i class="material-icons-two-tone">map</i>Territory Partner
            <i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
        <ul class="sub-menu">
            <li><a href="<?php echo $_companyBase; ?>add-territory-partner">Add Territory Partner</a></li>
            <li><a href="<?php echo $_companyBase; ?>manage-territory-partner">Manage Territory Partner</a></li>
            <li><a href="<?php echo $_companyBase; ?>manage-field-orders">Field Orders</a></li>
            <li><a href="<?php echo $_companyBase; ?>field-orders-summary">Field Orders Summary</a></li>
            <li><a href="<?php echo $_bdmBase; ?>tp-invoices">TP Invoices</a></li>
            <li><a href="<?php echo $_bdmBase; ?>my-assigned-tps-stock">Assigned TPs Stock</a></li>
        </ul>
    </li>

    <li>
        <a href=""><i class="material-icons-two-tone">store</i>Channel Partner
            <i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
        <ul class="sub-menu">
            <li><a href="<?php echo $_companyBase; ?>add-channel-partner">Add Channel Partner</a></li>
            <li><a href="<?php echo $_companyBase; ?>manage-channel-partner">Manage Channel Partner</a></li>
            <li><a href="<?php echo $_companyBase; ?>cp-stock">CP Stock Details</a></li>
        </ul>
    </li>

    <li>
        <a href=""><i class="material-icons-two-tone">storefront</i>District Manager
            <i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
        <ul class="sub-menu">
            <li><a href="<?php echo $_companyBase; ?>bdm-ms-shop-view">DM Report</a></li>
            <?php if (bdmMenuCan('location_change_requests')): ?><li><a href="<?php echo $_bdmBase; ?>location-change-requests">Location Change Requests</a></li><?php endif; ?>
        </ul>
    </li>

    <?php if (bdmMenuCan('district_note_add') || bdmMenuCan('district_note_manage')): ?>
    <li>
        <a href=""><i class="material-icons-two-tone">sticky_note_2</i>District Notes
            <i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
        <ul class="sub-menu">
            <?php if (bdmMenuCan('district_note_add')): ?><li><a href="<?php echo $_bdmBase; ?>add-district-note">Add Note</a></li><?php endif; ?>
            <?php if (bdmMenuCan('district_note_manage')): ?><li><a href="<?php echo $_bdmBase; ?>manage-district-notes">Manage Notes</a></li><?php endif; ?>
        </ul>
    </li>
    <?php endif; ?>

    <?php if (bdmMenuCan('courier_amount_requests')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>courier-amount-requests"><i class="material-icons-two-tone">local_shipping</i>Courier Amount Requests</a>
    </li>
    <?php endif; ?>

    <?php if ($_shopInvoiceReqEligible && bdmMenuCan('shop_invoice_permission_requests')): ?>
    <li>
        <a href="<?php echo $_bdmBase; ?>shop-invoice-permission-requests"><i class="material-icons-two-tone">assignment_return</i>Shop Invoice Permission Requests</a>
    </li>
    <?php endif; ?>

    <li>
        <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
        <ul class="sub-menu">
            <li><a href="<?php echo $_bdmBase; ?>change-password">Change Password</a></li>
            <li>
                <a href="<?php echo $_bdmBase; ?>logout" onclick="return confirm('You want to logout confirm?');">Logout</a>
            </li>
        </ul>
    </li>
</ul>

</div>

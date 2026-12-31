<?php require_once __DIR__ . '/../shared/db-helpers.php';
require_once __DIR__ . '/../shared/PortalRolePermissions.php';
$_menu_tp_id     = (int)($Login_user_IDvl ?? 0);
$_menu_tp_row    = mysqli_fetch_assoc(mysqli_query($db_conn, "SELECT stock_initialized FROM territory_partners WHERE id='".db_esc($_menu_tp_id)."' AND is_active=1 LIMIT 1"));
$_tp_can_invoice = $_menu_tp_row && (int)$_menu_tp_row['stock_initialized'] === 1;

// Role-based sidebar visibility (shared/PortalRolePermissions.php). A
// page_key with no row configured for this TP's role defaults to visible —
// see that file's doc comment — so this never hides anything Company hasn't
// explicitly restricted yet. $_tpRoleId is set by checksession.php on every
// request.
$_tpRoleId = (int) ($_SESSION['TP_ROLE_ID'] ?? 0);
function tpMenuCan(string $pageKey): bool {
    global $db_conn, $_tpRoleId;
    if ($_tpRoleId <= 0) { return true; } // role system not yet active for this login
    return portalRoleAllows($db_conn, $_tpRoleId, $pageKey, 'view');
}
?>
<div class="app-menu">
    <ul class="accordion-menu">

        <li>
            <a href="dashboard.php"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
        </li>

        <!-- 2026-12-10 ask: its own dedicated page, not the whole Dashboard
             scrolled down to it ("dashboard la irukkura template ahh katta
             venam") — shows just the Stage Requirements card (Napkin/
             Diaper/Balance per level), nothing else. -->
        <?php if (tpMenuCan('gbc')): ?>
        <li>
            <a href="gbc-chapter5.php"><i class="material-icons-two-tone">military_tech</i>GBC Chapter 5</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('mis_report')): ?>
        <li>
            <a href="mis-report.php"><i class="material-icons-two-tone">assessment</i>MIS Report</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('custom_report')): ?>
        <li>
            <a href="custom-report.php"><i class="material-icons-two-tone">table_chart</i>Custom Report</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('invoice_report')): ?>
        <li>
            <a href="invoice-report.php"><i class="material-icons-two-tone">receipt_long</i>Invoice Report</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('manage_orders')): ?>
        <li>
            <a href="#"><i class="material-icons-two-tone">assignment_turned_in</i>DM Orders<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <li><a href="manage-orders.php">Manage Orders</a></li>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('purchase_order_add') || tpMenuCan('purchase_order_manage') || tpMenuCan('emergency_requests') || tpMenuCan('advance_payment_add') || tpMenuCan('advance_payment_manage')): ?>
        <li>
            <a href="#"><i class="material-icons-two-tone">shopping_cart</i>Product Order<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <?php require_once __DIR__ . '/include/PurchaseOrderBlock.php'; if (!tpPurchaseOrderBlocked() && tpMenuCan('purchase_order_add')): ?>
                <li><a href="add-purchase-order.php">Purchase Order</a></li>
                <?php endif; ?>
                <?php if (tpMenuCan('purchase_order_manage')): ?><li><a href="manage-purchase-orders.php">My Purchase Orders</a></li><?php endif; ?>
                <?php if (tpMenuCan('emergency_requests')): ?><li><a href="my-emergency-requests.php">My Emergency Requests</a></li><?php endif; ?>
                <?php if (tpMenuCan('advance_payment_add')): ?><li><a href="add-advance-payment.php">Advance Payment</a></li><?php endif; ?>
                <?php if (tpMenuCan('advance_payment_manage')): ?><li><a href="manage-advance-payments.php">My Advance Payments</a></li><?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <!-- Reward Points -->
        <?php if (tpMenuCan('reward_points_pur')): ?>
        <li>
            <a href="reward-points.php"><i class="material-icons-two-tone">analytics</i>Reward Points: Pur</a>
        </li>
        <?php endif; ?>
        <?php if (tpMenuCan('reward_points_sls')): ?>
        <li>
            <a href="reward-points-sls.php"><i class="material-icons-two-tone">analytics</i>Reward Points: Sls</a>
        </li>
        <?php endif; ?>
        <?php if (tpMenuCan('zone_leaderboard')): ?>
        <li>
            <a href="my-zone-leaderboard.php"><i class="material-icons-two-tone">military_tech</i>Your Zone: Competitor Points</a>
        </li>
        <?php endif; ?>


        <?php if (tpMenuCan('wallet_history')): ?>
        <li>
            <a href="wallet-history.php"><i class="material-icons-outlined">wallet</i>Wallet History</a>
        </li>
        <?php endif; ?>
        <?php if (tpMenuCan('referrals')): ?>
        <li>
            <a href="my-referrals.php"><i class="material-icons-outlined">groups</i>My Referrals</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('gstr1') || tpMenuCan('gstr3b')): ?>
        <li>
            <a href="#"><i class="material-icons-two-tone">analytics</i>GST Reports<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <?php if (tpMenuCan('gstr1')): ?><li><a href="gstr1.php">GSTR1</a></li><?php endif; ?>
                <?php if (tpMenuCan('gstr3b')): ?><li><a href="gstr3b.php">GSTR3B</a></li><?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('demofree_add') || tpMenuCan('demofree_manage')): ?>
        <li>
            <a href="#"><i class="material-icons-two-tone">done</i>Demo/Free/Damage<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <?php if (tpMenuCan('demofree_add')): ?><li><a href="demofree-new.php">Add Demo/Free/Damage</a></li><?php endif; ?>
                <?php if (tpMenuCan('demofree_manage')): ?><li><a href="demofree-manage.php">Manage Demo/Free/Damage</a></li><?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('manage_return')): ?>
        <li>
            <a href="manage-return.php"><i class="material-icons-two-tone">done</i>Manage Return</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('debit_note')): ?>
        <li>
            <a href="debit-note.php"><i class="material-icons-two-tone">done</i>Debit Note</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('district_note_add') || tpMenuCan('district_note_manage')): ?>
        <li>
            <a href=""><i class="material-icons-two-tone">sticky_note_2</i>District Notes
                <i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <?php if (tpMenuCan('district_note_add')): ?><li><a href="add-district-note.php">Add Note</a></li><?php endif; ?>
                <?php if (tpMenuCan('district_note_manage')): ?><li><a href="manage-district-notes.php">Manage Notes</a></li><?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('overall_stock')): ?>
        <li>
            <a href="#"><i class="material-icons-two-tone">done</i>Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <li><a href="overall-stock.php">Overall Stock</a></li>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('shop_add') || tpMenuCan('shop_manage') || tpMenuCan('shop_invoice_add') || tpMenuCan('shop_invoice_manage') || tpMenuCan('shop_report')): ?>
        <li>
            <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Shop (Retailers)<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <?php if (tpMenuCan('shop_add')): ?><li><a href="shop-add.php">Add Shop</a></li><?php endif; ?>
                <?php if (tpMenuCan('shop_manage')): ?><li><a href="shop-manage.php">Manage Shop</a></li><?php endif; ?>
                <?php if ($_tp_can_invoice && tpMenuCan('shop_invoice_add')): ?><li><a href="shop-invoice-add.php?invuser=shop">Add Invoice</a></li><?php endif; ?>
                <?php if (tpMenuCan('shop_invoice_manage')): ?><li><a href="shop-manage-invoice.php">Manage Invoice</a></li><?php endif; ?>
                <?php if (tpMenuCan('shop_report')): ?><li><a href="shop-report.php">Shop Report</a></li><?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('customer_add') || tpMenuCan('customer_manage') || tpMenuCan('customer_invoice_add') || tpMenuCan('customer_invoice_manage')): ?>
        <li>
            <a href="#"><i class="material-icons-two-tone">star</i>Customer<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <?php if (tpMenuCan('customer_add')): ?><li><a href="customer-add.php">Add Customer</a></li><?php endif; ?>
                <?php if (tpMenuCan('customer_manage')): ?><li><a href="customer-manage.php">Manage Customer</a></li><?php endif; ?>
                <?php if ($_tp_can_invoice && tpMenuCan('customer_invoice_add')): ?><li><a href="customer-invoice-add.php?invuser=customer">Add Invoice</a></li><?php endif; ?>
                <?php if (tpMenuCan('customer_invoice_manage')): ?><li><a href="customer-manage-invoice.php">Manage Invoice</a></li><?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('agreement')): ?>
        <li>
            <a href="agreement.php"><i class="material-icons-two-tone">description</i>Agreement</a>
        </li>
        <?php endif; ?>

        <?php if (tpMenuCan('account_manager')): ?>
        <li>
            <a href="account-manager.php"><i class="material-icons-two-tone">info</i>Account Manager</a>
        </li>
        <?php endif; ?>

        <li>
            <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <?php if (tpMenuCan('my_profile')): ?><li><a href="my-profile.php">My Profile</a></li><?php endif; ?>
                <li><a href="change-password.php">Change Password</a></li>
                <li><a href="logout.php" onclick="return confirm('You want to logout confirm?');">Logout</a></li>
            </ul>
        </li>

    </ul>
</div>

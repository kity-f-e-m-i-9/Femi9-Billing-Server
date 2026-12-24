<?php require_once __DIR__ . '/../shared/db-helpers.php';
$_wUid   = mysqli_real_escape_string($db_conn, $Login_user_IDvl);
$_wUtype = mysqli_real_escape_string($db_conn, $Login_user_TYPEvl);
$_wCredits   = (float)(mysqli_fetch_array(mysqli_query($db_conn,
    "SELECT COALESCE(SUM(commission_amount),0) FROM wallet_monthly_sls_report WHERE refer_by_usertype='".db_esc($_wUtype)."' AND refer_by_userid='".db_esc($_wUid)."'"))[0] ?? 0);
$_wWithdrawn = (float)(mysqli_fetch_array(mysqli_query($db_conn,
    "SELECT COALESCE(SUM(amount),0) FROM wallet_withdraw WHERE user_type='".db_esc($_wUtype)."' AND user_id='".db_esc($_wUid)."' AND req_status='approved'"))[0] ?? 0);
$walletBalance = $_wCredits - $_wWithdrawn;

// Static sidebar-page list for the Global Search modal's "Page" category —
// mirrors femi_menu.php's own link list (label/url/tpMenuCan page_key) so
// typing a feature name (e.g. "purchase order", "gst") jumps straight to
// that page, same as femi_menu.php already role-gates its own sidebar link
// for it. tpMenuCan() is defined by femi_menu.php, which every TP page
// includes before this file — function_exists guards the rare case this
// file is ever included on its own. 2026-12-23, user-requested.
$_tpSearchPages = [
    ['label' => 'Dashboard', 'url' => 'dashboard.php'],
    ['label' => 'GBC Chapter 5', 'url' => 'gbc-chapter5.php', 'key' => 'gbc'],
    ['label' => 'MIS Report', 'url' => 'mis-report.php', 'key' => 'mis_report'],
    ['label' => 'Invoice Report', 'url' => 'invoice-report.php', 'key' => 'invoice_report'],
    ['label' => 'Manage Orders (DM Orders)', 'url' => 'manage-orders.php', 'key' => 'manage_orders'],
    ['label' => 'Add Purchase Order', 'url' => 'add-purchase-order.php', 'key' => 'purchase_order_add'],
    ['label' => 'My Purchase Orders', 'url' => 'manage-purchase-orders.php', 'key' => 'purchase_order_manage'],
    ['label' => 'My Emergency Requests', 'url' => 'my-emergency-requests.php', 'key' => 'emergency_requests'],
    ['label' => 'Add Advance Payment', 'url' => 'add-advance-payment.php', 'key' => 'advance_payment_add'],
    ['label' => 'My Advance Payments', 'url' => 'manage-advance-payments.php', 'key' => 'advance_payment_manage'],
    ['label' => 'Reward Points: Pur', 'url' => 'reward-points.php', 'key' => 'reward_points_pur'],
    ['label' => 'Reward Points: Sls', 'url' => 'reward-points-sls.php', 'key' => 'reward_points_sls'],
    ['label' => 'Your Zone: Competitor Points', 'url' => 'my-zone-leaderboard.php', 'key' => 'zone_leaderboard'],
    ['label' => 'Wallet History', 'url' => 'wallet-history.php', 'key' => 'wallet_history'],
    ['label' => 'My Referrals', 'url' => 'my-referrals.php', 'key' => 'referrals'],
    ['label' => 'GSTR1', 'url' => 'gstr1.php', 'key' => 'gstr1'],
    ['label' => 'GSTR3B', 'url' => 'gstr3b.php', 'key' => 'gstr3b'],
    ['label' => 'Add Demo/Free/Damage', 'url' => 'demofree-new.php', 'key' => 'demofree_add'],
    ['label' => 'Manage Demo/Free/Damage', 'url' => 'demofree-manage.php', 'key' => 'demofree_manage'],
    ['label' => 'Manage Return', 'url' => 'manage-return.php', 'key' => 'manage_return'],
    ['label' => 'Debit Note', 'url' => 'debit-note.php', 'key' => 'debit_note'],
    ['label' => 'Add District Note', 'url' => 'add-district-note.php', 'key' => 'district_note_add'],
    ['label' => 'Manage District Notes', 'url' => 'manage-district-notes.php', 'key' => 'district_note_manage'],
    ['label' => 'Overall Stock', 'url' => 'overall-stock.php', 'key' => 'overall_stock'],
    ['label' => 'Add Shop', 'url' => 'shop-add.php', 'key' => 'shop_add'],
    ['label' => 'Manage Shop', 'url' => 'shop-manage.php', 'key' => 'shop_manage'],
    ['label' => 'Add Shop Invoice', 'url' => 'shop-invoice-add.php?invuser=shop', 'key' => 'shop_invoice_add'],
    ['label' => 'Manage Shop Invoice', 'url' => 'shop-manage-invoice.php', 'key' => 'shop_invoice_manage'],
    ['label' => 'Shop Report', 'url' => 'shop-report.php', 'key' => 'shop_report'],
    ['label' => 'Add Customer', 'url' => 'customer-add.php', 'key' => 'customer_add'],
    ['label' => 'Manage Customer', 'url' => 'customer-manage.php', 'key' => 'customer_manage'],
    ['label' => 'Add Customer Invoice', 'url' => 'customer-invoice-add.php?invuser=customer', 'key' => 'customer_invoice_add'],
    ['label' => 'Manage Customer Invoice', 'url' => 'customer-manage-invoice.php', 'key' => 'customer_invoice_manage'],
    ['label' => 'Agreement', 'url' => 'agreement.php', 'key' => 'agreement'],
    ['label' => 'Account Manager', 'url' => 'account-manager.php', 'key' => 'account_manager'],
    ['label' => 'My Profile', 'url' => 'my-profile.php', 'key' => 'my_profile'],
    ['label' => 'Change Password', 'url' => 'change-password.php'],
];
$_tpSearchPages = array_values(array_filter($_tpSearchPages, function ($p) {
    if (empty($p['key'])) { return true; }
    return function_exists('tpMenuCan') ? tpMenuCan($p['key']) : true;
}));
?>
<div class="app-header">
    <nav class="navbar navbar-light navbar-expand-lg">
        <div class="container-fluid">
            <a class="hide-sidebar-toggle-button tp-mobile-menu-toggle" href="#">
                <i class="material-icons-outlined">menu</i>
            </a>
            <div class="navbar-nav" id="navbarNav">
                <style>
                    #tp-logoTable { border-collapse: collapse; width: 100%; }
                    #tp-logoTable td { padding: 5px; }
                    #tp-logoTable h1 { font-size: 15px; text-transform: capitalize; padding: 0; margin: 0; color: #d97706; }
                    #tp-logoTable h2 { font-size: 13px; color: #999; padding: 0; margin: 0; }
                    #tp-logoTable h3 { font-size: 11px; color: #003333; padding: 0; margin: 0; font-weight: 400; }
                    /* The base template pins .app-header to a fixed offset that assumes
                       its 340px sidebar is always visible — on real mobile widths the
                       sidebar is off-canvas, so that offset squeezes this header into a
                       tiny box and the account logo/name overflow it. It also relies on
                       Bootstrap's .navbar-expand-lg, which switches the nav to a stacked
                       "collapsed" layout below 992px expecting a working toggler button —
                       this theme never wires one up, so below that width the name block
                       and the account icon wrap onto their own line and spill outside the
                       header's fixed-height white box instead of staying in one row.
                       Scoped to TP pages only (this file is included on every one) rather
                       than touching the shared main.css used by every portal. */
                    /* The REAL cause of the header looking broken/overlapped on mobile
                       this whole time: main.css gives .app-sidebar .logo (the small
                       white rounded box with the hamburger icon, from logo.php) its own
                       position:fixed + translateX at <=1199px specifically so it floats
                       on screen as a compact mobile top bar even while the rest of
                       .app-sidebar slides off-canvas. This app's app-header.php renders
                       a SECOND, separate fixed header on top of that for the same
                       breakpoint — the two were never designed to coexist, so they
                       landed in the same screen region and overlapped. Since
                       app-header.php already shows richer info (name, wallet, account
                       switcher), the fix is to hide the theme's own floating logo box on
                       mobile and move its hamburger toggle into this header instead. */
                    .tp-mobile-menu-toggle {
                        display: none;
                        width: 38px; height: 38px; border-radius: 50%; background: #f3f4f6;
                        align-items: center; justify-content: center; flex: 0 0 auto; margin-right: 6px;
                    }
                    .tp-mobile-menu-toggle .material-icons-outlined { font-size: 24px; color: #293442; }
                    @media (max-width: 1199px) {
                        .app-sidebar .logo { display: none !important; }
                        .tp-mobile-menu-toggle { display: flex !important; }
                        /* main.css sets .app-sidebar to height:100vh, which on
                           mobile is the LARGEST possible viewport — as if the
                           browser's own address bar/bottom toolbar were fully
                           collapsed. Whenever that browser chrome is actually
                           on screen (varies by browser, OS version, and even
                           scroll position — never a fixed pixel amount), the
                           sidebar overflows past the real visible area and its
                           last menu items land underneath the toolbar. 100dvh
                           ("dynamic viewport height") is the modern fix built
                           for exactly this — it tracks the CURRENT visible
                           height live as browser chrome shows/hides, no
                           per-device guessing needed. Kept as a second
                           declaration (not a replacement) so browsers that
                           don't understand dvh yet just ignore this line and
                           fall back to main.css's own 100vh untouched. */
                        .app-sidebar { height: 100dvh; }
                        .app-sidebar .app-menu {
                            overflow-y: auto !important;
                            -webkit-overflow-scrolling: touch !important;
                            /* Small fixed cushion so the last item never sits
                               flush against the very bottom edge. Not trying
                               to solve OS-level gesture-bar/notch safe areas
                               here — that needs viewport-fit=cover on every
                               page's own <meta name="viewport">, a separate,
                               wider change (see the plain 100dvh fix above,
                               which already covers the actual reported case:
                               the browser's own address/tool bar). */
                            padding-bottom: 16px !important;
                        }
                    }
                    @media (max-width: 991px) {
                        .app-header { left: 0 !important; right: auto !important; width: 100% !important; box-sizing: border-box !important; }
                        /* Bootstrap's .navbar is itself display:flex, and with only one
                           child (.container-fluid) a flex parent doesn't reliably stretch
                           that child to 100% just because the child says width:100% —
                           that's what left a small white box (sized to its content)
                           floating at the left with a transparent gap, and the account
                           logo pinned separately at .app-header's real right edge, instead
                           of one full-width white bar. Switching .navbar to a plain block
                           removes that ambiguity entirely — .container-fluid's own flex
                           rules below do the actual row layout. */
                        .app-header .navbar {
                            display: block !important;
                            height: auto !important; min-height: 60px; padding: 8px 10px;
                            width: 100% !important; box-sizing: border-box !important;
                        }
                        .app-header .navbar > .container-fluid {
                            display: flex !important; flex-wrap: nowrap !important;
                            align-items: center !important; justify-content: space-between !important;
                            gap: 6px; width: 100% !important; box-sizing: border-box;
                        }
                        /* flex:1 1 auto with min-width:0 lets the browser shrink this all
                           the way to 0 (hiding the name entirely) once space is tight —
                           it needs a real floor so it always keeps some visible width. */
                        .app-header #navbarNav { min-width: 160px; flex: 1 1 auto; overflow: hidden; }
                        .app-header .d-flex { flex: 0 0 auto; display: flex !important; align-items: center; gap: 4px; }
                        #tp-logoTable tr { vertical-align: middle !important; }
                        #tp-logoTable td:first-child { padding-right: 4px; }
                        #tp-logoTable td:last-child { min-width: 0; padding-left: 0; }
                        #tp-logoTable h1, #tp-logoTable h2, #tp-logoTable h3 {
                            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
                        }
                        /* Keep the account logo vertically centered in line with the
                           name row, not riding high/low relative to it. */
                        .app-header .tp-account-toggle { display: flex !important; align-items: center; }
                    }
                    /* Per feedback: wallet balance shouldn't show on mobile at all (back
                       to the original behavior) — just name+details and the account
                       logo, in line with each other. Removing wallet frees up enough
                       width that the full name/TP-ID/mobile/"Territory Partner" block no
                       longer needs to be hidden or aggressively truncated down to a
                       name-only sliver, the way it did when wallet was competing for the
                       same row. */
                    @media (max-width: 1199px) {
                        .app-header .tp-wallet-toggle { display: none !important; }
                    }
                    @media (max-width: 400px) {
                        #tp-logoTable td:first-child > div { width: 30px !important; height: 30px !important; font-size: 13px !important; }
                        #tp-logoTable td { padding: 3px !important; vertical-align: middle !important; }
                        #tp-logoTable h1 { font-size: 11px !important; }
                        #tp-logoTable h2 { font-size: 9.5px !important; }
                        #tp-logoTable h3 { font-size: 8px !important; }
                    }
                    @media (min-width: 401px) and (max-width: 576px) {
                        #tp-logoTable h1 { font-size: 12px; }
                        #tp-logoTable h2 { font-size: 11px; }
                        #tp-logoTable h3 { font-size: 9px; }
                        #tp-logoTable td:first-child > div { width: 34px !important; height: 34px !important; font-size: 15px !important; }
                    }
                </style>
                <table id="tp-logoTable">
                    <tr valign="top">
                        <td>
                            <div style="width:45px;height:45px;border-radius:100%;background:linear-gradient(135deg,#f59e0b,#d97706);display:flex;align-items:center;justify-content:center;color:#fff;font-size:20px;font-weight:700;">
                                <?php echo strtoupper(substr($Login_user_name, 0, 1)); ?>
                            </div>
                        </td>
                        <td>
                            <h1><?php echo strtoupper($Login_user_name); ?></h1>
                            <h3><?php echo htmlspecialchars($Login_user_tp_id); ?></h3>
                            <h2><?php echo htmlspecialchars($Login_user_mobile); ?></h2>
                            <h3>Territory Partner</h3>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="d-flex">
                <style>
                    .tp-account-toggle .nav-notifications-toggle img {
                        width: 46px;
                        height: 46px;
                        object-fit: cover;
                        border-radius: 50%;
                        vertical-align: middle;
                    }
                    @media (max-width: 1100px) {
                        .tp-account-toggle { display: flex !important; }
                        /* main.css's .nav-notifications-toggle carries 6.5px 15px of its
                           own padding — added to the mobile hamburger toggle, avatar, name
                           column, and wallet pill all competing for the same narrow row,
                           that 15px each side was enough to push this logo entirely past
                           the right edge of the screen (present in the DOM, just invisible
                           off-viewport, not merely small/hard to see). Trimmed way down. */
                        .tp-account-toggle .nav-notifications-toggle { padding: 2px !important; }
                        /* Matches the "T" avatar circle's own size at each breakpoint —
                           wallet no longer competes for room in this row, so there's
                           space for the logo to be this size without pushing off-screen. */
                        .tp-account-toggle .nav-notifications-toggle img { width: 44px; height: 44px; }
                    }
                    @media (max-width: 400px) {
                        .tp-account-toggle .nav-notifications-toggle img { width: 45px; height: 45px; }
                    }
                        .notifications-dropdown.tp-account-dropdown {
                            position: fixed !important;
                            top: 62px !important;
                            right: 8px !important;
                            left: auto !important;
                            width: 220px !important;
                            max-width: calc(100vw - 16px) !important;
                            max-height: min(320px, calc(100vh - 80px)) !important;
                            z-index: 2000 !important;
                        }
                        /* Bootstrap's Popper-based positioning fights the forced
                           position:fixed above on mobile and can silently fail to open
                           the menu at all — driven manually below instead, so .show is
                           the only thing that controls visibility here. */
                        .notifications-dropdown.tp-account-dropdown:not(.show) { display: none !important; }
                        .notifications-dropdown.tp-account-dropdown.show { display: block !important; }
                        .tp-account-dropdown .dropdown-header { padding: 6px 10px !important; font-size: 10px !important; }
                        .tp-account-dropdown .notifications-dropdown-item { padding: 6px 10px !important; }
                        .tp-account-dropdown .notifications-dropdown-item-text p { font-size: 12.5px !important; }
                    }
                    /* Bootstrap's .navbar-expand-lg switches .navbar-nav to a stacked
                       column below 992px (expecting a collapse toggler this theme never
                       adds) — force it back to a single row so the account icon stays
                       inline instead of dropping onto its own line. */
                    @media (max-width: 991px) {
                        .app-header .navbar-nav { flex-direction: row !important; flex-wrap: nowrap !important; align-items: center !important; }
                    }
                </style>
                <ul class="navbar-nav">
                    <?php if (!empty($_SESSION['LOGGED_IN_VIA_COMPANY'])): ?>
                    <style>
                        .tp-back-to-company {
                            display: inline-flex; align-items: center; gap: 6px;
                            background: linear-gradient(135deg,#f59e0b,#d97706);
                            color: #fff; font-size: 13px; font-weight: 600;
                            padding: 8px 16px; border-radius: 30px;
                            text-decoration: none; white-space: nowrap;
                            box-shadow: 0 2px 6px rgba(217,119,6,0.35);
                            transition: filter .15s, transform .1s;
                        }
                        .tp-back-to-company:hover { filter: brightness(1.08); color: #fff; }
                        .tp-back-to-company:active { transform: scale(0.97); }
                        .tp-back-to-company .material-icons-outlined { font-size: 18px; }
                        @media (max-width: 1100px) {
                            .tp-back-to-company span.tp-back-label { display: none; }
                            .tp-back-to-company { padding: 8px 10px; }
                        }
                    </style>
                    <li class="nav-item" style="margin-top:8px;margin-right:4px;">
                        <a class="tp-back-to-company" href="../company/manage-territory-partner.php" title="Back to Company Login"
                           onclick="window.close(); setTimeout(function(){ window.location.href='../company/manage-territory-partner.php'; }, 300); return false;">
                            <i class="material-icons-outlined" style="transform:scaleX(-1);">logout</i><span class="tp-back-label">Back to Company</span>
                        </a>
                    </li>
                    <?php endif; ?>
                    <li class="nav-item" style="margin-top:8px;margin-right:4px;">
                        <style>
                            .tp-global-search-btn {
                                display: inline-flex; align-items: center; gap: 6px;
                                background: linear-gradient(135deg,#8b5cf6,#6d28d9);
                                color: #fff; font-size: 13px; font-weight: 600;
                                padding: 8px 16px; border-radius: 30px;
                                text-decoration: none; white-space: nowrap; border: none;
                                box-shadow: 0 2px 6px rgba(109,40,217,0.35);
                                transition: filter .15s, transform .1s;
                            }
                            .tp-global-search-btn:hover { filter: brightness(1.08); color: #fff; transform: translateY(-1px); box-shadow: 0 4px 10px rgba(109,40,217,0.45); }
                            .tp-global-search-btn:active { transform: scale(0.95); }
                            .tp-global-search-btn .material-icons-outlined { font-size: 20px; }
                            /* Below this width the label is dropped (mirrors .tp-back-to-company)
                               — without text to give it shape/width, the plain pill padding
                               collapsed to a flat, barely-visible sliver around the icon. Fixed
                               circle size + stronger shadow + a light ring keep it reading as a
                               tappable button on its own, not just a loose icon floating in the
                               header. 2026-12-23, user-requested ("button ah therila"). */
                            @media (max-width: 1100px) {
                                .tp-global-search-btn span.tp-gs-btn-label { display: none; }
                                .tp-global-search-btn {
                                    padding: 0; width: 42px; height: 42px; justify-content: center;
                                    box-shadow: 0 3px 8px rgba(109,40,217,0.5), 0 0 0 2px rgba(255,255,255,0.6) inset;
                                }
                            }
                        </style>
                        <a class="tp-global-search-btn" href="#" id="tpGlobalSearchToggle" title="Search Shops, Customers, Invoices, Pages">
                            <i class="material-icons-outlined">search</i><span class="tp-gs-btn-label">Search</span>
                        </a>
                    </li>
                    <li class="nav-item tp-wallet-toggle">
                        <a class="nav-link" href="wallet-history.php" style="margin-top:12px;">
                            <i class="material-icons-outlined">wallet</i>&nbsp;<b>₹<?php echo inr_format($walletBalance, 2); ?></b>
                        </a>
                    </li>

                    <li class="nav-item tp-account-toggle">
                        <a class="nav-link nav-notifications-toggle" id="tpDropDown" href="#">
                            <img src="../../assets/images/femi-logo.png"/>
                        </a>
                        <div class="dropdown-menu dropdown-menu-end notifications-dropdown tp-account-dropdown" aria-labelledby="tpDropDown">
                            <h6 class="dropdown-header">Territory Partner (<?php echo htmlspecialchars($Login_user_mobile); ?>)</h6>
                            <div class="notifications-dropdown-list">
                                <?php if (count($_SESSION['LINKED_ACCOUNTS'] ?? []) > 1): ?>
                                <h6 class="dropdown-header">Switch Account</h6>
                                <?php foreach ($_SESSION['LINKED_ACCOUNTS'] as $_acct): if ($_acct['type'] === $_SESSION['LOGIN_USER_TYPE']) continue; ?>
                                <a href="../login/switch-account.php?type=<?php echo urlencode($_acct['type']); ?>">
                                    <div class="notifications-dropdown-item">
                                        <div class="notifications-dropdown-item-text">
                                            <p class="bold-notifications-text"><?php echo htmlspecialchars($_acct['display_name']); ?> — <?php echo htmlspecialchars($_acct['name']); ?></p>
                                        </div>
                                    </div>
                                </a>
                                <?php endforeach; ?>
                                <?php endif; ?>
                                <h6 class="dropdown-header">Security</h6>
                                <a href="change-password.php">
                                    <div class="notifications-dropdown-item">
                                        <div class="notifications-dropdown-item-text">
                                            <p class="bold-notifications-text">Change Password</p>
                                        </div>
                                    </div>
                                </a>
                                <a href="logout.php" onclick="return confirm('You want to logout?');">
                                    <div class="notifications-dropdown-item">
                                        <div class="notifications-dropdown-item-text">
                                            <p class="bold-notifications-text">Logout</p>
                                        </div>
                                    </div>
                                </a>
                            </div>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
</div>
<br/>
<script>
(function () {
    // Driven manually (not via data-bs-toggle) so it doesn't depend on
    // Bootstrap's Popper positioning, which fights the position:fixed CSS
    // this menu needs on mobile and can silently fail to open there.
    var toggle = document.getElementById('tpDropDown');
    var menu = toggle ? toggle.closest('.nav-item').querySelector('.tp-account-dropdown') : null;
    if (!toggle || !menu) return;
    toggle.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        menu.classList.toggle('show');
    });
    document.addEventListener('click', function (e) {
        if (menu.classList.contains('show') && !menu.contains(e.target) && e.target !== toggle) {
            menu.classList.remove('show');
        }
    });
})();
</script>

<!-- Global Search modal — searches this TP's own Shops, Customers, Shop
     Invoices and Customer Invoices via global-search.php and jumps straight
     to the matching record's page. 2026-12-23, user-requested. Markup lives
     here (app-header.php) since every TP page includes this file once, so
     the search is available everywhere without touching each page. -->
<style>
    #tpGsModal {
        display: none; position: fixed; inset: 0; z-index: 3000;
        background: rgba(15,23,42,0.45); padding: 10vh 16px 16px;
    }
    #tpGsModal.show { display: block; }
    #tpGsBox {
        background: #fff; border-radius: 12px; max-width: 560px; margin: 0 auto;
        box-shadow: 0 20px 50px rgba(0,0,0,0.25); overflow: hidden; max-height: 70vh;
        display: flex; flex-direction: column;
    }
    #tpGsInputRow { display: flex; align-items: center; gap: 8px; padding: 14px 16px; border-bottom: 1px solid #eee; }
    #tpGsInputRow .material-icons-outlined { color: #94a3b8; }
    #tpGsInput { flex: 1 1 auto; border: none; outline: none; font-size: 16px; }
    #tpGsClose { cursor: pointer; color: #94a3b8; }
    #tpGsResults { overflow-y: auto; }
    .tp-gs-group-label {
        font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em;
        color: #94a3b8; padding: 10px 16px 4px;
    }
    .tp-gs-item {
        display: block; padding: 8px 16px; text-decoration: none; color: #1e293b;
        border-bottom: 1px solid #f8fafc;
    }
    .tp-gs-item:hover, .tp-gs-item.tp-gs-active { background: #f1f5f9; color: #1e293b; }
    .tp-gs-item .tp-gs-title { font-weight: 600; font-size: 14px; }
    .tp-gs-item .tp-gs-subtitle { font-size: 12px; color: #64748b; }
    #tpGsEmpty, #tpGsHint { padding: 24px 16px; text-align: center; color: #94a3b8; font-size: 13px; }
</style>
<div id="tpGsModal">
    <div id="tpGsBox">
        <div id="tpGsInputRow">
            <i class="material-icons-outlined">search</i>
            <input id="tpGsInput" type="text" placeholder="Search shops, customers, invoices…" autocomplete="off">
            <i class="material-icons-outlined" id="tpGsClose">close</i>
        </div>
        <div id="tpGsResults">
            <div id="tpGsHint">Type at least 2 letters — shop/customer name, mobile number, or invoice number.</div>
        </div>
    </div>
</div>
<script>
var TP_SEARCH_PAGES = <?php echo json_encode($_tpSearchPages); ?>;
</script>
<script>
(function () {
    var openBtn = document.getElementById('tpGlobalSearchToggle');
    var modal   = document.getElementById('tpGsModal');
    var input   = document.getElementById('tpGsInput');
    var results = document.getElementById('tpGsResults');
    var closeBtn = document.getElementById('tpGsClose');
    if (!openBtn || !modal) return;

    var debounceTimer = null;
    var activeRequest  = null;

    function openModal(e) {
        if (e) e.preventDefault();
        modal.classList.add('show');
        input.value = '';
        results.innerHTML = '<div id="tpGsHint">Type at least 2 letters — shop/customer name, mobile number, or invoice number.</div>';
        setTimeout(function () { input.focus(); }, 50);
    }
    function closeModal() { modal.classList.remove('show'); }

    openBtn.addEventListener('click', openModal);
    closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('show')) closeModal();
    });

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c];
        });
    }

    function render(items) {
        if (!items.length) {
            results.innerHTML = '<div id="tpGsEmpty">No matches found.</div>';
            return;
        }
        var groups = {};
        var order = [];
        items.forEach(function (it) {
            if (!groups[it.category]) { groups[it.category] = []; order.push(it.category); }
            groups[it.category].push(it);
        });
        var html = '';
        order.forEach(function (cat) {
            html += '<div class="tp-gs-group-label">' + escapeHtml(cat) + '</div>';
            groups[cat].forEach(function (it) {
                html += '<a class="tp-gs-item" href="' + it.url + '">'
                      + '<div class="tp-gs-title">' + escapeHtml(it.title) + '</div>'
                      + '<div class="tp-gs-subtitle">' + escapeHtml(it.subtitle || '') + '</div>'
                      + '</a>';
            });
        });
        results.innerHTML = html;
    }

    function matchingPages(q) {
        var ql = q.toLowerCase();
        return (window.TP_SEARCH_PAGES || []).filter(function (p) {
            return p.label.toLowerCase().indexOf(ql) !== -1;
        }).map(function (p) {
            return { category: 'Page', title: p.label, subtitle: '', url: p.url };
        });
    }

    input.addEventListener('input', function () {
        var q = input.value.trim();
        clearTimeout(debounceTimer);
        if (q.length < 2) {
            results.innerHTML = '<div id="tpGsHint">Type at least 2 letters — shop/customer name, mobile number, invoice number, or a page name.</div>';
            return;
        }
        // Page matches are a static client-side list — render them right
        // away so the sidebar-equivalent jump feels instant, then merge in
        // the data results once the AJAX call lands.
        var pageMatches = matchingPages(q);
        render(pageMatches);
        debounceTimer = setTimeout(function () {
            if (activeRequest) activeRequest.abort();
            activeRequest = new XMLHttpRequest();
            activeRequest.open('GET', 'global-search.php?q=' + encodeURIComponent(q), true);
            activeRequest.onload = function () {
                if (activeRequest.status === 200) {
                    try { render(pageMatches.concat(JSON.parse(activeRequest.responseText))); } catch (e) { /* ignore */ }
                }
            };
            activeRequest.send();
        }, 250);
    });
})();
</script>

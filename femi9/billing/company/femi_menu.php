<?php
$selectusertypeGET="select * from admin_log where username='".$_SESSION['LOGIN_USER']."'";
$fetchusertypeGET=mysqli_query($db_conn,$selectusertypeGET);
$resultusertypeGET=mysqli_fetch_array($fetchusertypeGET);
$LoginusertypeGET=$resultusertypeGET['usertype'];
require_once(__DIR__ . "/../shared/CompanyRolePageVisibility.php");
$__companyPageVisMap = ($LoginusertypeGET === 'users') ? getCompanyUserPageVisibilityMap($db_conn, $_SESSION['LOGIN_USER']) : [];
function cpv(string $slug): bool
{
    global $__companyPageVisMap;
    return companyPageVisible($__companyPageVisMap, $slug);
}
?>
<?php if ($LoginusertypeGET === 'stockviewer'): ?>
<div class="app-menu">
                <ul class="accordion-menu">
                    <li>
                        <a href="stock-viewer-dashboard.php"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
                    </li>
                    <li>
                        <a href="stock-viewer-by-profile.php"><i class="material-icons-two-tone">store</i>Stock Viewer</a>
                    </li>
                    <li>
                        <a href="#"><i class="material-icons-two-tone">inventory_2</i>Bundle<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="input-stock-bundles.php">Input Stock</a></li>
                            <li><a href="raw-material-bundles-manage.php">Manage Bundles</a></li>
                            <li><a href="raw-material-bundle-transfer.php">Bundle Transfer</a></li>
                            <li><a href="raw-material-bundles-by-product.php">Manage Bundles by Product</a></li>
                            <li><a href="neksomo-piece-pack-convert.php">Convert Pieces &harr; Packs</a></li>
                            <li><a href="manage-piece-pack-conversions.php">Manage Conversions</a></li>
                            <li><a href="raw-material-bundles-report.php">Bundle Report</a></li>
                            <li><a href="manage-covers.php">Covers</a></li>
                            <li><a href="manage-cartons.php">Cartons</a></li>
                            <li><a href="cover-carton-transfer.php">Covers &amp; Cartons Transfer</a></li>
                        </ul>
                    </li>
                    <li>
                        <a href="logout" onclick="return confirm('You want to logout confirm?');"><i class="material-icons-two-tone">power_settings_new</i>Logout</a>
                    </li>
                </ul>
            </div>
<?php else: ?>
<div class="app-menu">
                <ul class="accordion-menu">

					<?php /*?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">view_agenda</i>Report<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li>
                        <a href="users-network-sls"><i class="material-icons-two-tone">done</i>Users Network - Sales Report</a>
                    </li>
					<li>
                        <a href="other-channel-sales-report"><i class="material-icons-two-tone">done</i>Other Channel Sales Report</a>
                    </li>
					<li>
                        <a href="purchase-order-report-pending"><i class="material-icons-two-tone">done</i>Purchase order Report - Pending</a>
                    </li>
					<li>
                        <a href="purchase-order-report"><i class="material-icons-two-tone">done</i>Purchase order Report - Completed</a>
                    </li>
					<li>
                        <a href="GST-report"><i class="material-icons-two-tone">done</i>GST Report</a>
                    </li>
					
                        </ul>
                    </li>
					<?php */?>
					
<!-------------------------------------------------------------------------------------------------->
<!--------------------------------------------FINANCE----------------------------------------------->
<!-------------------------------------------------------------------------------------------------->					
					<?php if($LoginusertypeGET=="finance"){?>
					
					<li>
                        <a href="dashboard"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
                    </li>
					
					<li>
                        <a href="Report_company" class="active"><i class="material-icons-two-tone">view_agenda</i>Report - Company</a>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">view_agenda</i>Report - B2B<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="Report-First-Page" <?php if($current_page == 'Report-First-Page' || $current_page == 'Report-Details') echo 'class="active"'; ?>>Company to Distributor</a></li>
                            <li><a href="Report-TP-First-Page" <?php if($current_page == 'Report-TP-First-Page' || $current_page == 'Report-TP-Details') echo 'class="active"'; ?>>Territory Partner</a></li>
                        </ul>
                    </li>
					
					<li>
                        <a href="#"><i class="material-icons-two-tone">analytics</i>GST Reports<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="GSTR1">GSTR1</a></li>
						<li><a href="GSTR3B">GSTR3B</a></li>
                        </ul>
                    </li>
					
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Internal Stock Transfer<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="internal_transfer">Add Internal Stock Transfer</a></li>
						<li><a href="internal_transfer_manage">Manage Internal Stock Transfer</a></li>
						<li><a href="internal_transfer_return_manage">Credit Notes (Transfer Returns)</a></li>
						<li><a href="internal_transfer_auto">Auto Transfer for Orders</a></li>
						<li><a href="transfer-price">Transfer Price</a></li>
						<li><a href="purchase-bills-hc-to-llp">Purchase Bills (Health Care → LLP)</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="manage-warehouses"><i class="material-icons-two-tone">warehouse</i>Manage Godowns</a>
                    </li>

					<li>
                        <a href="godown-stock-move"><i class="material-icons-two-tone">swap_horiz</i>Move Stock Between Godowns</a>
                    </li>

					<!-----<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Stock Return<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="stock_return_pending">Pending</a></li>
						<li><a href="stock_return_accepted">Accepted</a></li>
						<li><a href="stock_return_rejected">Rejected</a></li>
                        </ul>
                    </li>---->
					
					<li class="active-page">
                        <a href="stock_request_pending_accounts" class="active"><i class="material-icons-two-tone">done</i>Stock Request</a>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Input Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-input">Add Input Stock</a></li>
                        <li><a href="manage-input">Manage Input Stocks</a></li>
						<li><a href="add-input-users">Add Input Stock Users</a></li>
                        <li><a href="manage-input-users">Manage Input Stocks Users</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Overall Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="overall-stock">Company Overall Stock</a></li>
                            <li><a href="overall-stock-users">Overall Stock - Users</a></li>
                            <li><a href="neksomo-purchase-stock">Neksomo Purchase Stock</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>OT Channel Sales<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="ot-sale-cat">Category</a></li>
						<li><a href="ot-sale-add">Add Sale</a></li>
						<li><a href="ot-sale-import">Import Sales</a></li>
						<li><a href="ot-sale-view">Manage Sales</a></li>
						<li><a href="ot-sale-manage-return">Manage Return</a></li>
						<li><a href="ot-order-whatsapp-pdf">WhatsApp Order PDF</a></li>
                        </ul>
                    </li>
					<li>
                        <a href="OT-Report-Detail-Page"><i class="material-icons-two-tone">view_agenda</i>Report - OT Channel</a>
                    </li>


					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Delivery Note(INV)<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="invoiceDLN?invuser=super_stockiest">SS Invoice</a></li>
							<li><a href="invoiceDLN?invuser=stockiest">Stockist Invoice</a></li>
							<li><a href="invoiceDLN?invuser=distributor">Distributor Invoice</a></li>
							<li><a href="ShopDLN">Shop Invoice</a></li>
							<li><a href="CustomerDLN">Customer Invoice</a></li>
                        </ul>
                    </li>
					
					<li>
                        <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li>
                                <a href="logout" onclick="return confirm('You want to logout confirm?');">Logout (Finance)</a>
                            </li>
                        </ul>
                    </li>
					<?php }?>


<!-------------------------------------------------------------------------------------------------->
<!--------------------------------------------NEKSOMO------------------------------------------------>
<!-------------------------------------------------------------------------------------------------->
					<?php if($LoginusertypeGET=="neksomo"){?>

					<li>
                        <a href="dashboard"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
                    </li>

					<li>
                        <a href="add-expense"><i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;margin-right:3px;">receipt_long</i>Add Expense</a>
                    </li>
					<li>
                        <a href="manage-expense"><i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;margin-right:3px;">receipt_long</i>Manage Expense</a>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">sell</i>Sale to Femi9 LLP<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="neksomo-llp-piece-sale.php">Add Entry</a></li>
						<li><a href="neksomo-llp-piece-sale-manage.php">Manage Entries</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">shopping_cart</i>Purchase Rate (Femi9 LLP)<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="neksomo-llp-piece-purchase-rate.php">Add Entry</a></li>
						<li><a href="neksomo-llp-piece-purchase-rate-manage.php">Manage Entries</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">local_shipping</i>Purchase from Manufacturer<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="neksomo-manufacturer-purchase.php">Add Purchase</a></li>
						<li><a href="neksomo-manufacturer-purchase-manage.php">Manage Purchases</a></li>
						<li><a href="neksomo-vendor-add.php">Add Vendor</a></li>
						<li><a href="neksomo-vendor-manage.php">Manage Vendors</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">inventory_2</i>Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="neksomo-purchase-stock.php">Purchase Stock</a></li>
						<li><a href="input-stock-bundles.php">Input Stock — Raw Bundles</a></li>
						<li><a href="raw-material-bundles-manage.php">Manage Bundles</a></li>
						<li><a href="raw-material-bundle-transfer.php">Bundle Transfer</a></li>
						<li><a href="raw-material-bundles-by-product.php">Manage Bundles by Product</a></li>
						<li><a href="neksomo-piece-pack-convert.php">Convert Pieces &harr; Packs</a></li>
						<li><a href="manage-piece-pack-conversions.php">Manage Conversions</a></li>
						<li><a href="raw-material-bundles-report.php">Bundle Report</a></li>
						<li><a href="manage-covers.php">Manage Covers</a></li>
						<li><a href="manage-cartons.php">Manage Cartons</a></li>
						<li><a href="cover-carton-transfer.php">Covers &amp; Cartons Transfer</a></li>
						<li><a href="neksomo-company-stock.php">Company Stock</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">add_box</i>Products<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="neksomo-product-add.php">Add Product</a></li>
						<li><a href="neksomo-manage-products.php">Manage Products</a></li>
						<li><a href="neksomo-product-map-list.php">Map Products</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="Report_company" class="active"><i class="material-icons-two-tone">view_agenda</i>Report - Company</a>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">view_agenda</i>Report - B2B<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="Report-First-Page" <?php if($current_page == 'Report-First-Page' || $current_page == 'Report-Details') echo 'class="active"'; ?>>Company to Distributor</a></li>
                            <li><a href="Report-TP-First-Page" <?php if($current_page == 'Report-TP-First-Page' || $current_page == 'Report-TP-Details') echo 'class="active"'; ?>>Territory Partner</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">analytics</i>GST Reports<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="GSTR1">GSTR1</a></li>
						<li><a href="GSTR3B">GSTR3B</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Internal Stock Transfer<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="internal_transfer">Add Internal Stock Transfer</a></li>
						<li><a href="internal_transfer_manage">Manage Internal Stock Transfer</a></li>
						<li><a href="internal_transfer_return_manage">Credit Notes (Transfer Returns)</a></li>
						<li><a href="internal_transfer_auto">Auto Transfer for Orders</a></li>
						<li><a href="transfer-price">Transfer Price</a></li>
                        </ul>
                    </li>

					<li class="active-page">
                        <a href="stock_request_pending_accounts" class="active"><i class="material-icons-two-tone">done</i>Stock Request</a>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Input Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-input">Add Input Stock</a></li>
                        <li><a href="manage-input">Manage Input Stocks</a></li>
						<li><a href="add-input-users">Add Input Stock Users</a></li>
                        <li><a href="manage-input-users">Manage Input Stocks Users</a></li>
                        </ul>
                    </li>

					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>OT Channel Sales<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="ot-sale-cat">Category</a></li>
						<li><a href="ot-sale-add">Add Sale</a></li>
						<li><a href="ot-sale-import">Import Sales</a></li>
						<li><a href="ot-sale-view">Manage Sales</a></li>
						<li><a href="ot-sale-manage-return">Manage Return</a></li>
						<li><a href="ot-order-whatsapp-pdf">WhatsApp Order PDF</a></li>
                        </ul>
                    </li>
					<li>
                        <a href="OT-Report-Detail-Page"><i class="material-icons-two-tone">view_agenda</i>Report - OT Channel</a>
                    </li>


					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Delivery Note(INV)<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="invoiceDLN?invuser=super_stockiest">SS Invoice</a></li>
							<li><a href="invoiceDLN?invuser=stockiest">Stockist Invoice</a></li>
							<li><a href="invoiceDLN?invuser=distributor">Distributor Invoice</a></li>
							<li><a href="ShopDLN">Shop Invoice</a></li>
							<li><a href="CustomerDLN">Customer Invoice</a></li>
                        </ul>
                    </li>

					<li>
                        <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li>
                                <a href="logout" onclick="return confirm('You want to logout confirm?');">Logout (Neksomo)</a>
                            </li>
                        </ul>
                    </li>
					<?php }?>


<!-------------------------------------------------------------------------------------------------->
<!--------------------------------------------ADMIN------------------------------------------------->
<!-------------------------------------------------------------------------------------------------->

                    <?php 
                    // Get current page name
                    $current_page = basename($_SERVER['PHP_SELF'], '.php');
                    ?>
					
					<?php if($LoginusertypeGET=="admin"){?>

					<li>
                        <a href="dashboard"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
                    </li>
					<li>
						<a href="#"><i class="material-icons-two-tone">place</i>Location<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
							<li><a href="manage-partner-location"><i class="material-icons-two-tone">place</i>Partner Location</a></li>
							<li><a href="manage-partner-location-layers"><i class="material-icons-two-tone">layers</i>Location Layers</a></li>
							<li>
								<a href="#">Remapping<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<li><a href="remapping-sst">Stockist</a></li>
									<li><a href="remapping_distributor">Distributor</a></li>
									<li><a href="remapping_superdistributor">Super Distributor</a></li>
									<li><a href="remapping_shop">Shop</a></li>
									<li><a href="remapping_customer">Customer</a></li>
									<li><a href="remapping-tp-ss.php">Territory Partner</a></li>
								</ul>
							</li>
						</ul>
					</li>
					<!----------------------Channel Partner--------------------------->
					<li>
						<a href="#"><i class="material-icons-two-tone">handshake</i>Channel Partner<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
							<li><a href="add-channel-partner">Add Channel Partner</a></li>
							<?php if(cpv('channel_partner__manage_channel_partner')){?><li><a href="manage-channel-partner">Manage Channel Partner</a></li><?php }?>
							<?php if(cpv('channel_partner__manage_agreements_cp')){?><li><a href="manage-agreements">Manage Agreements (CP)</a></li><?php }?>
							<li>
								<a href="#">Wallet<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<?php if(cpv('channel_partner__cp_wallet_commission_calculator')){?><li><a href="cp-wallet-commission-calculator">CP Wallet Commission Calculator</a></li><?php }?>
									<?php if(cpv('channel_partner__manage_cp_wallet_commission')){?><li><a href="manage-cp-wallet-commission">Manage CP Wallet Commission</a></li><?php }?>
								</ul>
							</li>
							<li>
								<a href="#">Orders<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<?php if(cpv('channel_partner__cp_purchase_orders')){?><li><a href="cp-today-orders.php">CP Purchase Order</a></li><?php }?>
									<?php if(cpv('channel_partner__manage_cp_invoices')){?><li><a href="manage-cp-invoices.php">CP Invoices</a></li><?php }?>
									<?php if(cpv('channel_partner__cp_stock')){?><li><a href="cp-stock">CP Stock</a></li><?php }?>
									<?php if(cpv('channel_partner__dm_shop_invoices')){?><li><a href="ms_prorders">DM Shop Invoice</a></li><?php }?>
								</ul>
							</li>
							<?php if(cpv('channel_partner__district_sales_report')){?><li><a href="cp-district-sales-report">District Sales Report</a></li><?php }?>
						</ul>
					</li>
					<li>
						<a href="dashboard-crm"><i class="material-icons-two-tone">insights</i>CRM Dashboard</a>
					</li>
					<!----------------------Territory Partner--------------------------->
					<li>
						<a href="#"><i class="material-icons-two-tone">map</i>Territory Partner<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
							<li><a href="add-territory-partner">Add Territory Partner</a></li>
							<li><a href="manage-territory-partner">Manage Territory Partner</a></li>
							<li><a href="manage-agreements?tab=tp">Manage Agreements (TP)</a></li>
							<li><a href="manage-zones">Manage Zones</a></li>
							<li>
								<a href="#">Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<li><a href="tp-stock">TP Stock</a></li>
									<li><a href="add-tp-input-stock">Add TP Input Stock</a></li>
									<li><a href="tp-emergency-stock-requests.php">TP Emergency Stock Requests</a></li>
								</ul>
							</li>
							<li>
								<a href="#">Orders &amp; Invoices<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<li><a href="tp-today-orders">Purchase Order</a></li>
									<li><a href="manage-tp-invoices">TP Invoices</a></li>
									<li><a href="tp-cnote-manage">TP Return Invoice</a></li>
									<li><a href="tp-po-screenshot-review">PO Screenshot Review</a></li>
									<li><a href="shop-invoice-permission-requests">Shop Invoice Permission Requests</a></li>
								</ul>
							</li>
							<li>
								<a href="#">Payments<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<li><a href="manage-tp-advance-payments">TP Advance Payments</a></li>
									<li><a href="manage-tp-advance-submissions">TP Advance Payment Submissions</a></li>
									<li><a href="tp-zone-advance-payments">TP Zone wise Advance Payments</a></li>
									<li><a href="tp-paid-vs-billed-by-zone">TP Paid vs Billed by Zone</a></li>
								</ul>
							</li>
							<li>
								<a href="#">Rewards &amp; Bonus<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<li><a href="tp-bonus-points-calculator">TP Bonus Calculator</a></li>
									<li><a href="tp-bonus-advance-payments">Manage TP Bonus Points</a></li>
									<li><a href="tp-wallet-referral-calculator">TP Wallet Referral Calculator</a></li>
								</ul>
							</li>
							<li>
								<a href="#">Reports<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
								<ul class="sub-menu">
									<li><a href="tp-monthwise-target-report">TP Month-wise Target Report</a></li>
									<li><a href="tp-active-status-check">Active TP Status Check</a></li>
								</ul>
							</li>
						</ul>
					</li>
					<!----------------------Stock Transfers--------------------------->
					<li>
						<a href="#"><i class="material-icons-two-tone">swap_horiz</i>Stock Transfers<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
							<li><a href="add-godown-to-location">Godown → Location</a></li>
							<li><a href="add-location-to-godown">Location → Godown</a></li>
							<li><a href="manage-pl-godown-transfers">All Transfers</a></li>
							<li><a href="purchase-bills-hc-to-llp">Purchase Bills (Health Care → LLP)</a></li>
						</ul>
					</li>
					<!----------------------Internal Stock Transfer (finance login only, see femi_menu.php's FINANCE branch above)--------------------------->
					<li>
						<a href="#"><i class="material-icons-two-tone">store</i>Trade Partners (Legacy Tiers)<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
					<!----------------------C&F--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>C&F<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="add_cf">Add C&F</a></li>
                            <li><a href="manage_cf">Manage&nbsp;C&F</a></li>
							<li><a href="user-invoice-add?invuser=candf">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=candf">Manage Invoice</a></li>
                        </ul>
                    </li>
					<!----------------------Super Stockist--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Super Stockist<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="add_ss">Add Super Stockist</a></li>
                            <li><a href="cat-view-ss">Manage&nbsp;Category</a></li>
                            <li><a href="manage_ss">Manage&nbsp;Super&nbsp;Stockist</a></li>
							<li><a href="user-invoice-add?invuser=super_stockiest">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=super_stockiest">Manage Invoice</a></li>
                            <li><a href="deactiveusers?invuser=super_stockiest">Deactive Users</a></li>
                        </ul>
                    </li>
					<!----------------------Stockist--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Stockist<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="cat-add-st">Add Category</a></li>
                            <li><a href="cat-view-st">Manage Category</a></li>
							<!----<li><a href="assigned_taluk.php">Assigned Taluk</a></li>--->
                            <li><a href="stockist-add">Add Stockist</a></li>
                            <li><a href="stockist-manage">Manage Stockist</a></li>
							<li><a href="user-invoice-add?invuser=stockiest">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=stockiest">Manage Invoice</a></li>
							<li><a href="overallusers_stockist?invuser=stockiest">Overall&nbsp;Stockist</a></li>
							<li><a href="deactiveusers?invuser=stockiest">Deactive Users</a></li>
                        </ul>
                    </li>
					<!----------------------Super Distributor--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Super-Distributor<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="super_Distributor_add">Add Super-Distributor</a></li>
                            <li><a href="super_Distributor_manage">Manage Super-Distributor</a></li>
                            <li><a href="cat-view-sdt">Manage Category</a></li>
							<li><a href="user-invoice-add?invuser=super_distributor">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=super_distributor">Manage Invoice</a></li>
							<li><a href="super_Distributor_overallusers?invuser=super_distributor">Overall&nbsp;Super-Distributor</a></li>
							<li><a href="super_Distributor_overallusers2">Onboardwise&nbsp;Super-Distributor</a></li>
							<li><a href="deactiveusers?invuser=super_distributor">Deactive Users</a></li>
                        </ul>
                    </li>
					<!----------------------Distributor--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Distributor<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="Distributor-add?usertype=Distributor">Add Distributor</a></li>
							<!----<li><a href="Distributor-add?usertype=OpenArea">Add Open Area</a></li>---->
                            <li><a href="Distributor-manage">Manage Distributor</a></li>
                            <li><a href="cat-view-dt">Manage Category</a></li>
							<li><a href="user-invoice-add?invuser=distributor">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=distributor">Manage Invoice</a></li>
							<li><a href="overallusers?invuser=distributor">Overall&nbsp;Distributor</a></li>
							<li><a href="overallusers2">Onboardwise&nbsp;Distributor</a></li>
							<li><a href="deactiveusers?invuser=distributor">Deactive Users</a></li>
                        </ul>
                    </li>
					<!----------------------Shop(Retailers)--------------------------->
					<li>
                       <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Shop (Retailers)
<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="shop-cat-add">Add Category</a></li>
                            <li><a href="shop-cat-manage">Manage Category</a></li>
                            <li><a href="Shop-add">Add Shop</a></li>
                            <li><a href="Shop-manage">Manage Shop</a></li>
                            <li><a href="overallusers_shop?invuser=shop">Overall&nbsp;Shop</a></li>
							<li><a href="shop-user-invoice-add?invuser=shop">Add Invoice</a></li>
                            <li><a href="shop-user-manage-invoice">Manage Invoice</a></li>
                        </ul>
                    </li>
					<!----------------------Customers--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">star</i>Customer<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="add-customer">Add Customer</a></li>
                            <li><a href="manage-customer">Manage Customer</a></li>
							<li><a href="customer-user-invoice-add?invuser=customer">Add Invoice</a></li>
                            <li><a href="customer-user-manage-invoice">Manage Invoice</a></li>

                        </ul>
                    </li>
						</ul>
					</li>
					<li>
						<a href="#"><i class="material-icons-two-tone">group</i>Staff &amp; Teams<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
					<!----------------------Marketting Staff--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">star</i>Marketing Staff<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="ms_add">Add Marketing Staff</a></li>
                            <li><a href="ms_manage">Manage Marketing Staff</a></li>
                            <li>
                                <a href="#">Manage Team<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                                <ul class="sub-menu">
                                    <li><a href="manage-marketing-team-levels">Manage Team Levels</a></li>
                                    <li><a href="ms-team-view">Tree View</a></li>
                                    <li><a href="ms-team-shop-view">Shop View</a></li>
                                    <li><a href="ms-location-assignment-report">Location Assignment Report</a></li>
                                </ul>
                            </li>
							<?php // "No Orders Report" hidden from menu, 2026-11-12 (user request) -- still reachable by direct URL (used by the Sales BDM bridge + ms-order-invoice-add.php's redirects, so not hard-blocked), file kept on disk. "DM Shop Invoices" moved into the Channel Partner submenu (2026-12-01, user request). ?>
							<li><a href="ms-shop-coverage-report">New Shop Coverage</a></li>
							<li><a href="sm-asm-tp-monthly-sales-export">District TP Monthly Sales</a></li>
							<li><a href="ms_expenses">Expenses Report</a></li>
							<li><a href="manage-daily-assign-district-tps">Daily Assign District TPs</a></li>
							<li><a href="daily-assign-report">Daily Assign Report</a></li>
							<li><a href="work-start-requests">Work Start Requests</a></li>
							<li><a href="ms-daily-visit-report">MS Daily Visit Report</a></li>
                        </ul>
                    </li>
					<!----------------------Sales BDM--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">badge</i>Sales BDM<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="salesbdm_add">Add Sales BDM</a></li>
                            <li><a href="salesbdm_manage">Manage Sales BDM</a></li>
                            <li>
                                <a href="#">Manage Team<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                                <ul class="sub-menu">
                                    <li><a href="manage-salesbdm-team-levels">Manage Team Levels</a></li>
                                    <li><a href="salesbdm-team-view">Tree View</a></li>
                                    <li><a href="salesbdm-team-report">Our Team Report</a></li>
                                </ul>
                            </li>
                            <li><a href="salesbdm-kpi-report">KPI</a></li>
                            <li><a href="manage-district-notes">District Notes</a></li>
                            <li><a href="location-change-requests">Location Change Requests</a></li>
                            <li><a href="salesbdm-tp-coverage-export">TP Coverage Export (per BDM)</a></li>
                        </ul>
                    </li>
					<!----------------------Users--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">people</i>Users<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="users_add">Add Users</a></li>
                            <li><a href="users_manage">Manage Users</a></li>
                        </ul>
                    </li>
					 <!----------------------Manage Portal Roles--------------------------->
					 <li>
                        <a href="manage-portal-roles.php"><i class="material-icons-two-tone">admin_panel_settings</i>Manage Portal Roles</a>
                    </li>
					 <!----------------------Manage Company Roles--------------------------->
					 <li>
                        <a href="manage-company-roles.php"><i class="material-icons-two-tone">badge</i>Manage Company Roles</a>
                    </li>
						</ul>
					</li>
					<li>
						<a href="#"><i class="material-icons-two-tone">inventory_2</i>Stock &amp; Inventory<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
					<!----------------------Products--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Products<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<?php if(cpv('products__add_product')){?><li><a href="Products">Add Product</a></li><?php }?>
                        <?php if(cpv('products__manage_products')){?><li><a href="manage-products">Manage Products</a></li><?php }?>
						<li><a href="llp-purchase-rate.php">Purchase Rate (LLP) — Add Entry</a></li>
						<li><a href="llp-purchase-rate-manage.php">Purchase Rate (LLP) — Manage Entries</a></li>
						<?php if(cpv('products__set_opening_stock')){?><li><a href="op-stock">Set Opening Stock</a></li><?php }?>
						<?php if(cpv('products__overall_stock_company_users')){?><li>
							<a href="#">Overall Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
							<ul class="sub-menu">
								<li><a href="overall-stock">Company Overall Stock</a></li>
								<li><a href="overall-stock-users">Overall Stock - Users</a></li>
							</ul>
						</li><?php }?>
						<li><a href="Stock-First-Page">User Stock</a></li>
						<?php if(cpv('products__add_manage_competitor_brand')){?><li><a href="Competitor-brand">Add Competitor Brand</a></li>
                        <li><a href="Competitor-brand-manage">Manage Competitor Brand</a></li><?php }?>
                        </ul>
                    </li>
					<!----------------------Input Stock--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Input Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-input">Add Input Stock</a></li>
                        <li><a href="manage-input">Manage Input Stocks</a></li>
						<li><a href="add-input-users">Add Input Stock Users</a></li>
                        <li><a href="manage-input-users">Manage Input Stocks Users</a></li>
                        </ul>
                    </li>
					<!----------------------OT Channel Sales--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>OT Channel Sales<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="ot-sale-cat">Category</a></li>
						<li><a href="ot-sale-add">Add Sale</a></li>
						<li><a href="ot-sale-import">Import Sales</a></li>
						<li><a href="ot-sale-view">Manage Sales</a></li>
						<li><a href="ot-sale-manage-return">Manage Return</a></li>
						<li><a href="ot-order-whatsapp-pdf">WhatsApp Order PDF</a></li>
                        </ul>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Demo/Free/Damage<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="demofree_new">Add Demo/Free/Damage</a></li>
						<li><a href="demofree_manage">Manage Demo/Free/Damage</a></li>
                        </ul>
                    </li>
					<li>
					<a href="cnote_manage?invuser=super_stockiest"><i class="material-icons-two-tone">done</i>Manage Return<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
					</li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Debit Note<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-return">Add Return Stock</a></li>
                        <li><a href="manage-return">Manage Return Stocks</a></li>
                        </ul>
                    </li>
					
					<!-------<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Stock Return<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="stock_return_pending">Pending</a></li>
						<li><a href="stock_return_accepted">Accepted</a></li>
						<li><a href="stock_return_rejected">Rejected</a></li>
                        </ul>
                    </li>----->
					
					<!------<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Stock Request<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="stock_request_pending">Pending</a></li>
						<li><a href="stock_request_billed">Billed</a></li>
                        </ul>
                    </li>----->
						</ul>
					</li>
					<li>
						<a href="#"><i class="material-icons-two-tone">wallet</i>Finance &amp; Payments<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
                    <li>
                        <a href="#"><i class="material-icons-two-tone">money</i>Payment Entry<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-advance-payment">Add Payment Entry</a></li>
						<li><a href="manage-advance-payments">Manage Payment Entry</a></li>
						<li><a href="consolidated-manage-advance-payments">Consolidated Payment Entry</a></li>
						<li><a href="bonus-points-calculator">Bonus Calculator</a></li>
						<li><a href="bonus-advance-payments">Manage Bonus Points</a></li>
                        </ul>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">local_shipping</i>Courier<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<li><a href="courier-payment-settings">Courier Payment QR</a></li>
							<li><a href="manage-courier-payments">Courier Payments</a></li>
							<li><a href="courier-amount-requests">Courier Amount Requests</a></li>
							<li><a href="courier-no-txnid-requests">No Transaction ID Requests</a></li>
                        </ul>
                    </li>
					<li>
                    <a href="wallet_request"><i class="material-icons-outlined">wallet</i>Withdraw</a>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">wallet</i>Wallet History<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="cashback_report">Cashback History</a></li>
						<li><a href="referral_report">Referral Commission History</a></li>
						<li><a href="available_wallet">Available Wallet</a></li>
										<li><a href="available_wallet_cp">CP Wallet</a></li>
                        </ul>
                    </li>
					
					<!-----<li>
                        <a href="users_demo"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Users Demo</a>
                    </li>---->
					<li>
                        <a href="#"><i class="material-icons-two-tone">analytics</i>Reward Points<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="reward_points?pgeusr=2st&&femiusr=stockiest">Stockist's</a></li>
						<li><a href="reward_points_tp">Territory Partner's</a></li>
						<li><a href="Daily-Login-Report-First-Page">Daily Login Points</a></li>
                        </ul>
                    </li>
					<!--<li>
                        <a href="#"><i class="material-icons-two-tone">analytics</i>Reward Points: Sls<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="reward_points_sls?pgeusr=1ss&&femiusr=super_stockiest">Super Stockist's</a></li>
						<li><a href="reward_points_sls?pgeusr=2st&&femiusr=stockiest">Stockist's</a></li>
						<li><a href="reward_points_sls?pgeusr=3dst&&femiusr=distributor">Distributor's</a></li>
						<li><a href="reward_points_sls?pgeusr=4sdst&&femiusr=super_distributor">Super Distributor's</a></li>
                        </ul>
                    </li>-->
						</ul>
					</li>
					<li>
						<a href="#"><i class="material-icons-two-tone">insights</i>Reports &amp; Insights<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
                    <li>
                        <a href="#"><i class="material-icons-two-tone">wallet</i>Reports<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="custom-report.php"><i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;margin-right:3px;">table_chart</i>Custom Report</a></li>
						<li><a href="mis-report"><i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;margin-right:3px;">assessment</i>MIS Report</a></li>
						<li><a href="Report_company">Company</a></li>
						<li>
							<a href="#">B2B<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
							<ul class="sub-menu">
								<li><a href="Report-First-Page">Company to Distributor</a></li>
								<li><a href="Report-TP-First-Page">Territory Partner</a></li>
							</ul>
						</li>
						<li><a href="Retail-Report-First-Page">Retail</a></li>
						<li><a href="Retail-Report-Details-Distributor.php">Retail (D/SD)</a></li>
						<li><a href="Retail-Report-Details-TP.php">Retail (TP)</a></li>
						<li><a href="OT-Report-Detail-Page">OT Channel</a></li>
						<li><a href="channel-sales-report">Channel-wise Sales</a></li>
						<li><a href="product-tp-sales-report">Product-wise TP Sales</a></li>
						<li><a href="district-tp-stock-report">District-wise TP Stock</a></li>
						<li><a href="tp-multi-district-invoice-report">Multi-District TP Invoice Mismatch</a></li>
						<li><a href="tp-shop-invoice-report">TP Shop-wise Invoice Report</a></li>
						<li><a href="dm-target-achievement-export.php">DM Target vs Achievement (Excel)</a></li>
                        </ul>
                    </li>
                    <li>
                        <a href="#"><i class="material-icons-two-tone">military_tech</i>GBC<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<li><a href="gbc-qualifier">Qualifier</a></li>
							<li><a href="gbc-zone-champions">Zone Champions</a></li>
							<li><a href="tp-paid-vs-billed-by-zone">TP Paid vs Billed by Zone</a></li>
                        </ul>
                    </li>
					 <!----------------------Users Network--------------------------->
					 <li>
                        <a href="users-network"><i class="material-icons-two-tone">done</i>Users Network</a>
                    </li>
						</ul>
					</li>
					<li>
						<a href="#"><i class="material-icons-two-tone">receipt_long</i>Expense<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
							<li><a href="add-expense">Add Expense</a></li>
							<li><a href="manage-expense">Manage Expense</a></li>
						</ul>
					</li>
					<li>
						<a href="#"><i class="material-icons-two-tone">settings</i>Locations &amp; Settings<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
					<!----------------------Locations--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">cloud_queue</i>Location<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-country">Add Country</a></li>
                           <li><a href="manage-country">Manage Country</a></li>
                           <li><a href="add-state">Add State</a></li>
                           <li><a href="manage-state">Manage State</a></li>
                           <li><a href="add-district">Add District</a></li>
                           <li><a href="manage-district">Manage District</a></li>
                           <li><a href="add-taluk">Add Taluk</a></li>
                           <li><a href="manage-taluk">Manage Taluk</a></li>
                           <li><a href="add-pincode">Add Pincode</a></li>
                           <li><a href="manage-pincode">Manage Pincode</a></li>
							
							<!----<li><a href="upload-state">Upload Bulk State</a></li>
							 <li><a href="upload-district">Upload Bulk District</a></li>
							 <li><a href="upload-taluk">Upload Bulk Taluk</a></li>
							 <li><a href="upload-pincode">Upload Bulk Pincode</a></li>--->
                        </ul>
                    </li>

					<!-----<li class="active-page">
                        <a href="manage-coupon"><i class="material-icons-two-tone">done</i>Coupons</a>
                    </li>---->
					<!----
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Coupons<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="coupon">Add Coupons</a></li>
                            <li><a href="manage-coupon">Manage Coupons</a></li>
                        </ul>
                    </li>--->
					<!----------------------Unassigned--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Unassigned<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="undistrict">District</a></li>
							<li><a href="untaluk">Taluk</a></li>
							<!----<li><a href="unpincode">Pincode</a></li>--->
                        </ul>
                    </li>
					<li>
                        <a href="godown"><i class="material-icons-two-tone">dashboard</i>Company Profile</a>
                    </li>
					<!----------------------Offers--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">settings</i>Offers<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="offers_add">Add Offers</a></li>
                            <li><a href="offers_manage">Manage Offers</a></li>
                        </ul>
                    </li>
					<!----------------------Top Performers--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">badge</i>Top Performers<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="performers_add">Add Performers</a></li>
                            <li><a href="performers_manage">Manage Performers</a></li>
                        </ul>
                    </li>
					<!----------------------Scroll Message--------------------------->
					<li>
                        <a href="Update_scroll_msg"><i class="material-icons-two-tone">message</i>Scroll Message</a>
                    </li>
					<!-----<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Users<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="Stockist">Stockist</a></li>
                        </ul>
                    </li>---->
					<!----------------------Outlet--------------------------->
					<!------<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Outlet<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="Outlet-add">Add Outlet</a></li>
                            <li><a href="Outlet-manage">Manage Outlet</a></li>
							<li><a href="user-invoice-add?invuser=outlet">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=outlet">Manage Invoice</a></li>
                        </ul>
                    </li>---->
						</ul>
					</li>
					<li>
						<a href="#"><i class="material-icons-two-tone">admin_panel_settings</i>Admin &amp; Access<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
						<ul class="sub-menu">
					<li>
                        <a href="track-users"><i class="material-icons-two-tone">group</i>Track Users</a>
                    </li>
					<li>
                        <a href="stock-keeper-users"><i class="material-icons-two-tone">inventory_2</i>Stock Keeper Users</a>
                    </li>
					<!----------------------Security--------------------------->
					<li>
                        <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li>
                                <a href="change-password">Change Password</a>
                            </li>
                            <li>
                                <a href="logout" onclick="return confirm('You want to logout confirm?');">Logout (Admin)</a>
                            </li>
                        </ul>
                    </li>
						</ul>
					</li>
					
					<?php }?>
					
					
					
<!-------------------------------------------------------------------------------------------------->
<!--------------------------------------------USERS------------------------------------------------->
<!-------------------------------------------------------------------------------------------------->	

<?php if($LoginusertypeGET=="users"){?>


                    <?php if($resultusertypeGET['dash']==1){?>
                    <li><a href="dashboard"><i class="material-icons-two-tone">dashboard</i>Dashboard</a></li>
                    <?php }?>

					<!----------------------New section (users)--------------------------->
					<?php if(($resultusertypeGET['partner_location']??0)==1 || ($resultusertypeGET['channel_partner']??0)==1 || ($resultusertypeGET['territory_partner']??0)==1 || ($resultusertypeGET['stock_transfers']??0)==1){?>
					<li style="padding:10px 30px 4px;font-size:11px;font-weight:700;color:#aaa;text-transform:uppercase;letter-spacing:1px;cursor:default;pointer-events:none;">New</li>
					<?php }?>
					<?php if(($resultusertypeGET['partner_location']??0)==1){?>
					<li>
                        <a href="manage-partner-location"><i class="material-icons-two-tone">place</i>Partner Location</a>
                    </li>
					<li>
                        <a href="manage-partner-location-layers"><i class="material-icons-two-tone">layers</i>Location Layers</a>
                    </li>
					<?php }?>
					<!----------------------Channel Partner--------------------------->
					<?php if(($resultusertypeGET['channel_partner']??0)==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">handshake</i>Channel Partner<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<?php if((($resultusertypeGET['channel_partner_edit']??0)==1) && cpv('channel_partner__add_channel_partner')){?>
							<li><a href="add-channel-partner">Add Channel Partner</a></li>
							<?php }?>
							<?php if(cpv('channel_partner__manage_channel_partner')){?><li><a href="manage-channel-partner">Manage Channel Partner</a></li><?php }?>
							<?php if(cpv('channel_partner__dm_shop_invoices')){?><li><a href="ms_prorders">DM Shop Invoices</a></li><?php }?>
							<?php if(cpv('channel_partner__manage_agreements_cp')){?><li><a href="manage-agreements">Manage Agreements (CP)</a></li><?php }?>
							<?php if(cpv('channel_partner__cp_stock')){?><li><a href="cp-stock">CP Stock</a></li><?php }?>
							<?php if(cpv('channel_partner__cp_wallet_commission_calculator')){?><li><a href="cp-wallet-commission-calculator">CP Wallet Commission Calculator</a></li><?php }?>
							<?php if(cpv('channel_partner__manage_cp_wallet_commission')){?><li><a href="manage-cp-wallet-commission">Manage CP Wallet Commission</a></li><?php }?>
							<?php if(cpv('channel_partner__district_sales_report')){?><li><a href="cp-district-sales-report">District Sales Report</a></li><?php }?>
							<?php if(cpv('channel_partner__cp_purchase_orders')){?><li><a href="cp-today-orders.php">CP Purchase Orders</a></li><?php }?>
							<?php if(cpv('channel_partner__manage_cp_invoices')){?><li><a href="manage-cp-invoices.php">Manage CP Invoices</a></li><?php }?>
                        </ul>
                    </li>
					<?php }?>
					<?php if($resultusertypeGET['ms']==1){?>
					<li>
                        <a href="dashboard-crm"><i class="material-icons-two-tone">insights</i>CRM Dashboard</a>
                    </li>
					<?php }?>
					<!----------------------Territory Partner--------------------------->
					<?php if(($resultusertypeGET['territory_partner']??0)==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">map</i>Territory Partner<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<?php if(($resultusertypeGET['territory_partner_edit']??0)==1){?>
							<li><a href="add-territory-partner">Add Territory Partner</a></li>
							<?php }?>
							<li><a href="manage-territory-partner">Manage Territory Partner</a></li>
							<?php if(($resultusertypeGET['territory_partner_edit']??0)==1){?>
							<li><a href="manage-agreements?tab=tp">Manage Agreements (TP)</a></li>
							<li><a href="tp-stock">TP Stock</a></li>
							<li><a href="add-tp-input-stock">Add TP Input Stock</a></li>
							<li><a href="tp-today-orders">Purchase Order</a></li>
							<li><a href="tp-emergency-stock-requests.php">TP Emergency Stock Requests</a></li>
							<li><a href="manage-tp-invoices">TP Invoices</a></li>
								<li><a href="tp-cnote-manage">TP Return Invoice</a></li>
							<li><a href="manage-tp-advance-payments">TP Advance Payments</a></li>
							<li><a href="manage-tp-advance-submissions">TP Advance Payment Submissions</a></li>
							<li><a href="tp-zone-advance-payments">TP Zone wise Advance Payments</a></li>
							<li><a href="tp-paid-vs-billed-by-zone">TP Paid vs Billed by Zone</a></li>
							<li><a href="tp-monthwise-target-report">TP Month-wise Target Report</a></li>
							<li><a href="tp-active-status-check">Active TP Status Check</a></li>
							<li><a href="tp-po-screenshot-review">PO Screenshot Review</a></li>
							<li><a href="shop-invoice-permission-requests">Shop Invoice Permission Requests</a></li>
							<li><a href="tp-bonus-points-calculator">TP Bonus Calculator</a></li>
							<li><a href="tp-bonus-advance-payments">Manage TP Bonus Points</a></li>
							<li><a href="tp-wallet-referral-calculator">TP Wallet Referral Calculator</a></li>
							<li><a href="manage-zones">Manage Zones</a></li>
							<?php }?>
                        </ul>
                    </li>
					<?php }?>
					<!----------------------Stock Transfers--------------------------->
					<?php if(($resultusertypeGET['stock_transfers']??0)==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">swap_horiz</i>Stock Transfers<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<li><a href="add-godown-to-location">Godown → Location</a></li>
							<li><a href="add-location-to-godown">Location → Godown</a></li>
							<li><a href="manage-pl-godown-transfers">All Transfers</a></li>
                        </ul>
                    </li>
					<?php }?>
					<!----------------------Internal Stock Transfer (finance login only, see femi_menu.php's FINANCE branch above)--------------------------->

					<li><span class="divider"></span></li>

					<?php if($resultusertypeGET['report']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">sell</i>Purchase Rate (LLP)<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="llp-purchase-rate.php">Add Entry</a></li>
						<li><a href="llp-purchase-rate-manage.php">Manage Entries</a></li>
                        </ul>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">wallet</i>Reports<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="custom-report.php"><i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;margin-right:3px;">table_chart</i>Custom Report</a></li>
						<li><a href="mis-report"><i class="material-icons-outlined" style="font-size:15px;vertical-align:middle;margin-right:3px;">assessment</i>MIS Report</a></li>
						<li><a href="Report_company">Company</a></li>
						<li>
							<a href="#">B2B<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
							<ul class="sub-menu">
								<li><a href="Report-First-Page">Company to Distributor</a></li>
								<li><a href="Report-TP-First-Page">Territory Partner</a></li>
							</ul>
						</li>
						<li><a href="Retail-Report-First-Page">Retail</a></li>
						<li><a href="OT-Report-Detail-Page">OT Channel</a></li>
						<li><a href="channel-sales-report">Channel-wise Sales</a></li>
						<li><a href="product-tp-sales-report">Product-wise TP Sales</a></li>
						<li><a href="district-tp-stock-report">District-wise TP Stock</a></li>
						<li><a href="tp-multi-district-invoice-report">Multi-District TP Invoice Mismatch</a></li>
						<li><a href="tp-shop-invoice-report">TP Shop-wise Invoice Report</a></li>
                        </ul>
                    </li>
                    <li>
                        <a href="#"><i class="material-icons-two-tone">receipt_long</i>Expense<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<li><a href="add-expense">Add Expense</a></li>
							<li><a href="manage-expense">Manage Expense</a></li>
                        </ul>
                    </li>
                    <li>
                        <a href="#"><i class="material-icons-two-tone">military_tech</i>GBC<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<li><a href="gbc-qualifier">Qualifier</a></li>
							<li><a href="gbc-zone-champions">Zone Champions</a></li>
							<li><a href="tp-paid-vs-billed-by-zone">TP Paid vs Billed by Zone</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					
					<?php if($resultusertypeGET['payment_entry']==1 || $resultusertypeGET['manage_payment_entry']==1 || $resultusertypeGET['consolidated_payment_entry']==1 || $resultusertypeGET['bonus_calculator']==1 || $resultusertypeGET['manage_bonus_points']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">money</i>Payment Entry<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                        <?php if($resultusertypeGET['payment_entry']==1){?>
						    <li><a href="add-advance-payment">Add Payment Entry</a></li>
						<?php }?>
						<?php if($resultusertypeGET['manage_payment_entry']==1){?>
						    <li><a href="manage-advance-payments.php">Manage Payment Entry</a></li>
						<?php }?>
						<?php if($resultusertypeGET['consolidated_payment_entry']==1){?>
						    <li><a href="consolidated-manage-advance-payments">Consolidated Payment Entry</a></li>
						<?php }?>
						<?php if($resultusertypeGET['bonus_calculator']==1){?>
						    <li><a href="bonus-points-calculator">Bonus Calculator</a></li>
						<?php }?>
						<?php if($resultusertypeGET['manage_bonus_points']==1){?>
						    <li><a href="bonus-advance-payments">Manage Bonus Points</a></li>
						<?php }?>
                        </ul>
                    </li>
					<?php }?>
                    
					
					<?php if($resultusertypeGET['company_profile']==1){?>
					<li>
                        <a href="godown"><i class="material-icons-two-tone">dashboard</i>Company Profile</a>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">local_shipping</i>Courier<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							<li><a href="courier-payment-settings">Courier Payment QR</a></li>
							<li><a href="manage-courier-payments">Courier Payments</a></li>
							<li><a href="courier-amount-requests">Courier Amount Requests</a></li>
							<li><a href="courier-no-txnid-requests">No Transaction ID Requests</a></li>
                        </ul>
                    </li>
					<li>
                        <a href="track-users"><i class="material-icons-two-tone">group</i>Track Users</a>
                    </li>

					<?php }?>

					<?php if($resultusertypeGET['stock_keeper']==1){?>
					<li>
                        <a href="stock-keeper-users"><i class="material-icons-two-tone">inventory_2</i>Stock Keeper Users</a>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['users_demo']==1){?>
					<li>
                        <a href="users_demo"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Users Demo</a>
                    </li>
					
					<?php }?>
					
					<?php if($resultusertypeGET['reward_points']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">analytics</i>Reward Points<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="reward_points?pgeusr=2st&&femiusr=stockiest">Stockist's</a></li>
										<li><a href="reward_points_tp">Territory Partner's</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['demo_free']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Demo/Free/Damage<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="demofree_new">Add Demo/Free/Damage</a></li>
						<li><a href="demofree_manage">Manage Demo/Free/Damage</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['manage_return']==1){?>
					<<li>
					<a href="cnote_manage?invuser=super_stockiest"><i class="material-icons-two-tone">done</i>Manage Return<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
					</li>
					<?php }?>
					
					<?php if($resultusertypeGET['debit_note']==1){?>					
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Debit Note<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-return">Add Return Stock</a></li>
                        <li><a href="manage-return">Manage Return Stocks</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['stock_request']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Stock Request<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="stock_request_pending">Pending</a></li>
						<li><a href="stock_request_billed">Billed</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['products']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Products<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<?php if(cpv('products__add_product')){?><li><a href="Products">Add Product</a></li><?php }?>
                        <?php if(cpv('products__manage_products')){?><li><a href="manage-products">Manage Products</a></li><?php }?>
						<?php if(cpv('products__set_opening_stock')){?><li><a href="op-stock">Set Opening Stock</a></li><?php }?>
						<?php if(cpv('products__overall_stock_company_users')){?><li>
							<a href="#">Overall Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
							<ul class="sub-menu">
								<li><a href="overall-stock">Company Overall Stock</a></li>
								<li><a href="overall-stock-users">Overall Stock - Users</a></li>
							</ul>
						</li><?php }?>
						<?php if(cpv('products__add_manage_competitor_brand')){?><li><a href="Competitor-brand">Add Competitor Brand</a></li>
                        <li><a href="Competitor-brand-manage">Manage Competitor Brand</a></li><?php }?>
                        </ul>
                    </li>
					<?php }?>
					
										
					<?php if($resultusertypeGET['add_input_stock']==1 || $resultusertypeGET['manage_input_stock']==1 || $resultusertypeGET['add_input_stock_users']==1 || $resultusertypeGET['manage_input_stock_users']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Input Stock<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                        <?php if($resultusertypeGET['add_input_stock']==1){?>
						    <li><a href="add-input">Add Input Stock</a></li>
						<?php }?>
						<?php if($resultusertypeGET['manage_input_stock']==1){?>
                            <li><a href="manage-input">Manage Input Stocks</a></li>
                        <?php }?>
                        <?php if($resultusertypeGET['add_input_stock_users']==1){?>
                            <li><a href="add-input-users">Add Input Stock Users</a></li>
                        <?php }?>
                        <?php if($resultusertypeGET['manage_input_stock_users']==1){?>
                            <li><a href="manage-input-users">Manage Input Stocks Users</a></li>
                        <?php }?>
                        </ul>
                    </li>
					<?php }?>
					
					
					<?php if($resultusertypeGET['ot_channels']==1){?>					
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>OT Channel Sales<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="ot-sale-cat">Category</a></li>
						<li><a href="ot-sale-add">Add Sale</a></li>
						<li><a href="ot-sale-import">Import Sales</a></li>
						<li><a href="ot-sale-view">Manage Sales</a></li>
						<li><a href="ot-sale-manage-return">Manage Return</a></li>
						<li><a href="ot-order-whatsapp-pdf">WhatsApp Order PDF</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['location']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">cloud_queue</i>Location<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="add-country">Add Country</a></li>
                           <li><a href="manage-country">Manage Country</a></li>
                           <li><a href="add-state">Add State</a></li>
                           <li><a href="manage-state">Manage State</a></li>
                           <li><a href="add-district">Add District</a></li>
                           <li><a href="manage-district">Manage District</a></li>
                           <li><a href="add-taluk">Add Taluk</a></li>
                           <li><a href="manage-taluk">Manage Taluk</a></li>
                           <li><a href="add-pincode">Add Pincode</a></li>
                           <li><a href="manage-pincode">Manage Pincode</a></li>
                        </ul>
                    </li>
					<?php }?>

					<?php if($resultusertypeGET['ss']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Super Stockist<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="add_ss">Add Super Stockist</a></li>
                            <li><a href="cat-view-ss">Manage&nbsp;Category</a></li>
                            <li><a href="manage_ss">Manage&nbsp;Super&nbsp;Stockist</a></li>
							<li><a href="user-invoice-add?invuser=super_stockiest">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=super_stockiest">Manage Invoice</a></li>
                            <li><a href="deactiveusers?invuser=super_stockiest">Deactive Users</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['st']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Stockist<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="cat-add-st">Add Category</a></li>
                            <li><a href="cat-view-st">Manage Category</a></li>
							<!----<li><a href="assigned_taluk.php">Assigned Taluk</a></li>--->
                            <li><a href="stockist-add">Add Stockist</a></li>
                            <li><a href="stockist-manage">Manage Stockist</a></li>
							<li><a href="user-invoice-add?invuser=stockiest">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=stockiest">Manage Invoice</a></li>
							<li><a href="overallusers_stockist?invuser=stockiest">Overall&nbsp;Stockist</a></li>
							<li><a href="deactiveusers?invuser=stockiest">Deactive Users</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['sdt']==1){?>	
					
					<!----------------------Super Distributor--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Super-Distributor<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="super_Distributor_add">Add Super-Distributor</a></li>
                            <li><a href="super_Distributor_manage">Manage Super-Distributor</a></li>
							<li><a href="user-invoice-add?invuser=super_distributor">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=super_distributor">Manage Invoice</a></li>
							<li><a href="super_Distributor_overallusers?invuser=super_distributor">Overall&nbsp;Super-Distributor</a></li>
							<li><a href="super_Distributor_overallusers2">Onboardwise&nbsp;Super-Distributor</a></li>
							<li><a href="deactiveusers?invuser=super_distributor">Deactive Users</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['dt']==1){?>
					<!----------------------Distributor--------------------------->
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Distributor<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="Distributor-add?usertype=Distributor">Add Distributor</a></li>
							<!----<li><a href="Distributor-add?usertype=OpenArea">Add Open Area</a></li>---->
                            <li><a href="Distributor-manage">Manage Distributor</a></li>
							<li><a href="user-invoice-add?invuser=distributor">Add Invoice</a></li>
                            <li><a href="user-manage-invoice?invuser=distributor">Manage Invoice</a></li>
							<li><a href="overallusers?invuser=distributor">Overall&nbsp;Distributor</a></li>
							<li><a href="deactiveusers?invuser=distributor">Deactive Users</a></li>

                        </ul>
                    </li>
					
					<?php }?>
					
					<?php if($resultusertypeGET['shop']==1){?>
					<li>
                       <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Shop (Retailers)
<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
						<li><a href="shop-cat-add">Add Category</a></li>
                            <li><a href="shop-cat-manage">Manage Category</a></li>
                            <li><a href="Shop-add">Add Shop</a></li>
                            <li><a href="Shop-manage">Manage Shop</a></li>
							<li><a href="shop-user-invoice-add?invuser=shop">Add Invoice</a></li>
                            <li><a href="shop-user-manage-invoice">Manage Invoice</a></li>
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['cus']==1){?>					
					<li>
                        <a href="#"><i class="material-icons-two-tone">star</i>Customer<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="add-customer">Add Customer</a></li>
                            <li><a href="manage-customer">Manage Customer</a></li>
							<li><a href="customer-user-invoice-add?invuser=customer">Add Invoice</a></li>
                            <li><a href="customer-user-manage-invoice">Manage Invoice</a></li>
							
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['ms']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">star</i>Marketing Staff<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="ms_add">Add Marketing Staff</a></li>
                            <li><a href="ms_manage">Manage Marketing Staff</a></li>
                            <li>
                                <a href="#">Manage Team<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                                <ul class="sub-menu">
                                    <li><a href="manage-marketing-team-levels">Manage Team Levels</a></li>
                                    <li><a href="ms-team-view">Tree View</a></li>
                                    <li><a href="ms-team-shop-view">Shop View</a></li>
                                    <li><a href="ms-location-assignment-report">Location Assignment Report</a></li>
                                </ul>
                            </li>
							<?php // "No Orders Report" hidden from menu, 2026-11-12 (user request). "DM Shop Invoices" moved into the Channel Partner submenu (2026-12-01, user request). ?>
							<li><a href="ms-shop-coverage-report">New Shop Coverage</a></li>
							<li><a href="sm-asm-tp-monthly-sales-export">District TP Monthly Sales</a></li>
							<li><a href="manage-daily-assign-district-tps">Daily Assign District TPs</a></li>
							<li><a href="daily-assign-report">Daily Assign Report</a></li>
							<li><a href="work-start-requests">Work Start Requests</a></li>
							<li><a href="ms-daily-visit-report">MS Daily Visit Report</a></li>
                        </ul>
                    </li>
					<?php }?>

					<?php if(($resultusertypeGET['salesbdm_manage']??0)==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">badge</i>Sales BDM<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="salesbdm_add">Add Sales BDM</a></li>
                            <li><a href="salesbdm_manage">Manage Sales BDM</a></li>
                            <li>
                                <a href="#">Manage Team<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                                <ul class="sub-menu">
                                    <li><a href="manage-salesbdm-team-levels">Manage Team Levels</a></li>
                                    <li><a href="salesbdm-team-view">Tree View</a></li>
                                    <li><a href="salesbdm-team-report">Our Team Report</a></li>
                                </ul>
                            </li>
                            <li><a href="salesbdm-kpi-report">KPI</a></li>
                            <li><a href="manage-district-notes">District Notes</a></li>
                            <li><a href="location-change-requests">Location Change Requests</a></li>
                            <li><a href="salesbdm-tp-coverage-export">TP Coverage Export (per BDM)</a></li>
                        </ul>
                    </li>
					<?php }?>

					<?php if($resultusertypeGET['unassigned']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">sentiment_satisfied_alt</i>Unassigned<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="undistrict">District</a></li>
							<li><a href="untaluk">Taluk</a></li>
							<!----<li><a href="unpincode">Pincode</a></li>--->
                        </ul>
                    </li>
					<?php }?>
					
					<?php if($resultusertypeGET['remap']==1){?>
					<li>
                        <a href="#"><i class="material-icons-two-tone">card_giftcard</i>Re-mapping<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li><a href="remapping-sst">Stockist</a></li>
							<li><a href="remapping_distributor">Distributor</a></li>
							<li><a href="remapping_superdistributor">Super Distributor</a></li>
							<li><a href="remapping_shop">Shop</a></li>
							<li><a href="remapping-tp-ss.php">Territory Partner</a></li>
                        </ul>
                    </li>
					 <?php }?>
					
					<?php if($resultusertypeGET['users_network']==1){?>
					 <li>
                        <a href="users-network"><i class="material-icons-two-tone">done</i>Users Network</a>
                    </li>
					<?php }?>

					<?php require_once(__DIR__ . "/include/PermissionCheck.php"); if (hasPermission('portal_roles')): ?>
					 <li>
                        <a href="manage-portal-roles.php"><i class="material-icons-two-tone">admin_panel_settings</i>Manage Portal Roles</a>
                    </li>
					<?php endif; ?>
					<?php if (hasPermission('company_roles')): ?>
					 <li>
                        <a href="manage-company-roles.php"><i class="material-icons-two-tone">badge</i>Manage Company Roles</a>
                    </li>
					<?php endif; ?>

					<li>
                        <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li>
                                <a href="logout" onclick="return confirm('You want to logout confirm?');">Logout (Admin)</a>
                            </li>
                        </ul>
                    </li>


<?php }?>
                </ul>
            </div>
<?php endif; ?>

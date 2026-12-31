<div class="app-menu">

<?php 
$select_LoGuserDtailsMN="select * from marketing_staff where ms_mobile='".$_SESSION['LOGIN_USER']."'";
$fetch_LoGuserDtailsMN=mysqli_query($db_conn,$select_LoGuserDtailsMN);
$result_LoGuserDtailsMN=mysqli_fetch_array($fetch_LoGuserDtailsMN);
$LoginPasswordCheck=$result_LoGuserDtailsMN['password'];

// "My Team" is only meaningful for a DM/manager who actually has people
// reporting to them — hide the sidebar link entirely otherwise.
$hasTeamMN = false;
$loginMsIdMN = (int)($result_LoGuserDtailsMN['id'] ?? 0);
if ($loginMsIdMN > 0) {
    $teamChkMN = $db_conn->prepare("SELECT COUNT(*) AS n FROM marketing_staff WHERE manager_id=?");
    $teamChkMN->bind_param('i', $loginMsIdMN);
    $teamChkMN->execute();
    $hasTeamMN = (int)($teamChkMN->get_result()->fetch_assoc()['n'] ?? 0) > 0;
    $teamChkMN->close();
}

// Role-based sidebar visibility (shared/PortalRolePermissions.php), same
// system already wired for Territory Partner (territory-partner/femi_menu.php's
// tpMenuCan()). A page_key with no row configured for this login's role
// defaults to visible — see that file's doc comment — so this never hides
// anything Company hasn't explicitly restricted yet. No per-request session
// cache here (unlike TP's $_SESSION['TP_ROLE_ID']) since checksession.php's
// company "view as" bridge path returns early before reaching any such
// assignment — hasPortalPageAccess() is already memoized internally per
// request, so calling it per sidebar link is cheap regardless.
require_once __DIR__ . '/../shared/PortalRolePermissions.php';
function msMenuCan(string $pageKey): bool {
    global $db_conn, $loginMsIdMN;
    if ($loginMsIdMN <= 0) { return true; }
    return hasPortalPageAccess($db_conn, 'marketing', $loginMsIdMN, $pageKey);
}

if($LoginPasswordCheck=="12345678")
{ 
?>

<ul class="accordion-menu">
                        
                    <li>
                        <a href="#"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
                    </li>
					
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>Add Shop</a>
                    </li>
					
					<li>
                        <a href="#"><i class="material-icons-two-tone">view_agenda</i>Manage Shop</a>
                    </li>
					<li>
                        <a href="#"><i class="material-icons-two-tone">done</i>New Order</a>
                    </li>
					
					<li>
                        <a href="#"><i class="material-icons-two-tone">view_agenda</i>Manage Orders</a>
                    </li>
					
					
					
					 <li>
                        <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
							 <li><a href="change-password">Change Password</a></li>
                            <li>
                                <a href="logout" onclick="return confirm('You want to logout confirm?');">Logout</a>
                            </li>
                        </ul>
                    </li>
					
                </ul>

<?php }else{?>

                <ul class="accordion-menu">
                    <?php if (msMenuCan('dashboard')): ?>
                    <li>
                        <a href="dashboard"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
                    </li>
                    <?php endif; ?>

					<?php if (msMenuCan('shop_add')): ?>
					<li>
                        <a href="add_ss"><i class="material-icons-two-tone">done</i>Add Shop</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('shop_manage')): ?>
					<li>
                        <a href="manage_ss.php"><i class="material-icons-two-tone">view_agenda</i>Manage Shop</a>
                    </li>
					<?php endif; ?>


					<?php if (msMenuCan('order_get') || msMenuCan('order_no')): ?>
					<li>
                        <a href=""><i class="material-icons-two-tone">done</i>New Order
						<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <?php if (msMenuCan('order_get')): ?>
                            <li>
                                <a href="add_order?actorder=femi9getorder12aedrftgo23epmncl">Get Order</a>
                            </li>
                            <?php endif; ?>
							<?php if (msMenuCan('order_no')): ?>
							<li>
                                <a href="add_order?actorder=femi9noorder12aedrftgop2we4mncl">No Order</a>
                            </li>
                            <?php endif; ?>
                        </ul>
                    </li>
					<?php endif; ?>


					<?php if (msMenuCan('order_manage_product') || msMenuCan('order_manage_no')): ?>
					<li>
                        <a href=""><i class="material-icons-two-tone">view_agenda</i>Manage Order's
						<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <?php if (msMenuCan('order_manage_product')): ?>
                            <li>
                                <a href="manage_order_product">Product Orders</a>
                            </li>
                            <?php endif; ?>
							<?php if (msMenuCan('order_manage_no')): ?>
							<li>
                                <a href="manage_order">No Orders</a>
                            </li>
                            <?php endif; ?>
                        </ul>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('daily_visit_report')): ?>
					<li>
                        <a href="my-daily-visit-report"><i class="material-icons-two-tone">fact_check</i>My Daily Visit Report</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('assigned_tps_stock')): ?>
					<li>
                        <a href="my-assigned-tps"><i class="material-icons-two-tone">groups</i>Your Assigned TPs Stock</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('assigned_tp_reward_points')): ?>
					<li>
                        <a href="my-assigned-tp-reward-points"><i class="material-icons-two-tone">stars</i>Your TPs' Reward Points</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('firka_assignments')): ?>
					<li>
                        <a href="my-firka-assignments"><i class="material-icons-two-tone">assignment_ind</i>Firka Assignments</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('daily_work_start')): ?>
					<li>
                        <a href="daily-work-start"><i class="material-icons-two-tone">fact_check</i>Daily Work Start</a>
                    </li>
					<?php endif; ?>

					<?php if ($hasTeamMN && msMenuCan('work_start_requests')): ?>
					<li>
                        <a href="work-start-requests"><i class="material-icons-two-tone">rule</i>Work Start Requests</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('kpi')): ?>
					<li>
                        <a href="kpi"><i class="material-icons-two-tone">insights</i>KPI</a>
                    </li>
					<?php endif; ?>

					<?php if ($hasTeamMN && msMenuCan('daily_assign_district_tps')): ?>
					<li>
                        <a href="manage-daily-assign-district-tps"><i class="material-icons-two-tone">assignment_ind</i>Daily Assign District TPs</a>
                    </li>
					<?php endif; ?>
					<?php if ($hasTeamMN && msMenuCan('daily_assign_report')): ?>
					<li>
                        <a href="daily-assign-report"><i class="material-icons-two-tone">summarize</i>Daily Assign Report</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('awareness_campaign')): ?>
					<li>
                        <a href="awareness-campaign"><i class="material-icons-two-tone">campaign</i>Awareness Campaign</a>
                    </li>
					<?php endif; ?>

					<?php if ($hasTeamMN && msMenuCan('my_team')): ?>
					<li>
                        <a href="my-team"><i class="material-icons-two-tone">groups</i>My Team</a>
                    </li>
					<?php endif; ?>
					<?php if ($hasTeamMN && msMenuCan('team_tp_paid_vs_billed')): ?>
					<li>
                        <a href="my-team-tp-paid-vs-billed"><i class="material-icons-two-tone">account_balance_wallet</i>TP Paid vs Billed (Zone)</a>
                    </li>
					<?php endif; ?>

					<?php if (msMenuCan('expenses_add') || msMenuCan('expenses_manage')): ?>
					<li>
                        <a href=""><i class="material-icons-two-tone">done</i>Expenses
						<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <?php if (msMenuCan('expenses_add')): ?>
                            <li>
                                <a href="exp_add">Add Expenses</a>
                            </li>
                            <?php endif; ?>
							<?php if (msMenuCan('expenses_manage')): ?>
							<li>
                                <a href="exp_manage">Manage Expenses</a>
                            </li>
                            <?php endif; ?>
                        </ul>
                    </li>
					<?php endif; ?>

					<?php if($result_LoGuserDtails['user_position']==1 && (msMenuCan('reports_product_orders') || msMenuCan('reports_no_orders'))){?>
					<li>
                        <a href=""><i class="material-icons-two-tone">done</i>Reports
						<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                           <?php if (msMenuCan('reports_product_orders')): ?><li><a href="ms_prorders">Product Orders Report</a></li><?php endif; ?>
							<?php if (msMenuCan('reports_no_orders')): ?><li><a href="ms_noorders">No Orders Report</a></li><?php endif; ?>
							<!--<li><a href="stockist_sales_report">Stockist Sales Report</a></li>-->
                        </ul>
                    </li>
					<?php }?>

					 <li>
                        <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
                        <ul class="sub-menu">
                            <li>
                                <a href="change-password">Change Password</a>
                            </li>
                            <li>
                                <a href="logout" onclick="return confirm('You want to logout confirm?');">Logout</a>
                            </li>
                        </ul>
                    </li>
					
					
					
                </ul>
				
<?php }?>

            </div>
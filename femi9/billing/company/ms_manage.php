<?php require_once __DIR__ . '/../shared/PasswordService.php'; include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('ms');
$canEditMs   = hasPermission('ms_edit');
$canDeleteMs = hasPermission('ms_delete');
include("config.php");

require_once __DIR__ . '/../shared/env-loader.php';
require_once __DIR__ . '/../shared/EncryptionService.php';
$encryption = new EncryptionService();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$_chkAcctStatus = $db_conn->query("SHOW COLUMNS FROM marketing_staff LIKE 'account_status'");
if ($_chkAcctStatus && $_chkAcctStatus->num_rows === 0) {
    $db_conn->query("ALTER TABLE marketing_staff ADD COLUMN account_status VARCHAR(20) NOT NULL DEFAULT 'active'");
}

$statusFilter = $_GET['status'] ?? 'all';
if (!in_array($statusFilter, ['all', 'active', 'inactive'], true)) {
    $statusFilter = 'all';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <!-- The above 6 meta tags *must* come first in the head; any other head content must come *after* these tags -->

    <!-- Title -->
    <title>Manage Marketing Staff : <?php echo $business_name;?></title>

    <!-- Styles -->
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/highlight/styles/github-gist.css" rel="stylesheet">
    <link href="../../assets/plugins/datatables/datatables.min.css" rel="stylesheet">


    <!-- Theme Styles -->
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">

    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <link rel="icon" type="image/png" sizes="16x16" href="../../assets/images/neptune.png" />

    <!-- HTML5 shim and Respond.js for IE8 support of HTML5 elements and media queries -->
    <!-- WARNING: Respond.js doesn't work if you view the page via file:// -->
    <!--[if lt IE 9]>
        <script src="https://oss.maxcdn.com/html5shiv/3.7.3/html5shiv.min.js"></script>
        <script src="https://oss.maxcdn.com/respond/1.4.2/respond.min.js"></script>
        <![endif]-->
        
<style>
.password-container { display:inline-flex; align-items:center; gap:6px; background:#f8f9fa; padding:4px 8px; border-radius:6px; border:1px solid #e0e0e0; }
.password-toggle { cursor:pointer; display:inline-flex; align-items:center; gap:4px; color:#555; user-select:none; }
.password-toggle:hover { color:#667eea; }
.password-text { font-family:'Courier New',monospace; font-weight:600; color:#333; font-size:13px; }
.copy-btn { background:none; border:none; cursor:pointer; color:#667eea; padding:2px; display:inline-flex; align-items:center; }
</style>

    <style>
        .action-link { display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:6px;border:1px solid #e5e7eb;background:#fff;cursor:pointer;transition:all .15s;text-decoration:none;padding:0; }
        .action-link:hover { background:#f3f4f6;border-color:#d1d5db; }
        .action-link.delete:hover { background:#fef2f2;border-color:#fecaca; }
        .actions-group { display:inline-flex;align-items:center;gap:5px;white-space:nowrap; }
        .badge-active { display:inline-block;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:600;background:#d1fae5;color:#059669; }
        .badge-inactive { display:inline-block;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:600;background:#f3f4f6;color:#6b7280; }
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
                            <div class="col">
                                <div class="page-description">
								
								<?php if(isset($_REQUEST['addesuccess'])){?><div class="alert alert-success">Marketing Staff added success.</div><?php }?>
								
								<?php if(isset($_REQUEST['updatedSuccess'])){?><div class="alert alert-info">Changes saved success.</div><?php }?>
								
								<?php if(isset($_REQUEST['deletedDone'])){?><div class="alert alert-warning">Deleted ! one Marketing Staff details deleted success.</div><?php }?>
								
                                    <h1>
									<table class="headertble">
									<tr>
									<td>Manage Marketing Staff</td>
									<td><?php if ($canEditMs): ?><a href="ms_add.php" title="Add Customer">&#10011;</a><?php endif; ?></td>
									</tr>
									</table>
									</h1>
									<form method="get" style="display:inline-block;margin-bottom:10px;">
									    <label style="margin-right:6px;font-weight:600;">Status:</label>
									    <select name="status" onchange="this.form.submit()" style="padding:5px 10px;border-radius:6px;border:1px solid #d1d5db;">
									        <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All</option>
									        <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
									        <option value="inactive" <?php echo $statusFilter === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
									    </select>
									</form>
                                </div>
                            </div>
                        </div>
						
<?php
//----Continuos Serial Number In Next Page.......................
$num_rec_per_page=30;
if (isset($_GET["page"])) { $page  = $_GET["page"]; } else { $page=1; }; 
 $start_from = ($page-1) * $num_rec_per_page; 
$i= $start_from;
//---------------------------------------------------------------
//echo ++$i; 
?>


                        <div class="row">
                            <div class="col">
                                <div class="card">
                                    <div class="card-body">
                                        <div style="overflow-x:scroll;">
                                         <table id="datatable1" style="width:100%;">
                                            <thead>
                                                <tr>
                                                    <th>#</th>
                                                    <th>Name</th>
													<th>Mobile</th>
													<th>Password</th>
													<th>Email</th>
													<th>Address</th>
													<th>Team Level</th>
													<th>Status</th>
													<th>Actions</th>
                                                </tr>
                                            </thead>
											
											<tbody>
										<?php
										$_chkTL = $db_conn->query("SHOW COLUMNS FROM marketing_staff LIKE 'team_level_id'");
										if ($_chkTL && $_chkTL->num_rows === 0) {
											$db_conn->query("ALTER TABLE marketing_staff ADD COLUMN team_level_id INT NULL DEFAULT NULL AFTER user_position");
										}
										$db_conn->query("CREATE TABLE IF NOT EXISTS marketing_team_levels (
											id INT AUTO_INCREMENT PRIMARY KEY,
											level_rank INT NOT NULL,
											level_name VARCHAR(50) NOT NULL,
											created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
											UNIQUE KEY uk_level_rank (level_rank)
										)");
										$teamLevelMap = [];
										$resTeamLevels = $db_conn->query("SELECT id, level_name FROM marketing_team_levels");
										if ($resTeamLevels) {
											while ($rowTeamLevel = $resTeamLevels->fetch_assoc()) {
												$teamLevelMap[(int)$rowTeamLevel['id']] = $rowTeamLevel['level_name'];
											}
										}
										$_chkDel = $db_conn->query("SHOW COLUMNS FROM marketing_staff LIKE 'deleted_at'");
if ($_chkDel && $_chkDel->num_rows === 0) {
    $db_conn->query("ALTER TABLE marketing_staff ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL");
}
$select_product_list="select * from marketing_staff where deleted_at is null";
if ($statusFilter === 'active') {
    $select_product_list .= " and account_status = 'active'";
} elseif ($statusFilter === 'inactive') {
    $select_product_list .= " and account_status != 'active'";
}
$select_product_list .= " order by id desc";
										$fetch_product_list=mysqli_query($db_conn,$select_product_list);
										while($result_product_list=mysqli_fetch_array($fetch_product_list))
										{
											
											$product_id=base64_encode($result_product_list["id"]);
											?>
                                            
                                                <tr>
                                                    <td><?php echo ++$i; ?></td>
                                                    <td><?php echo htmlspecialchars((string)($result_product_list["ms_name"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
													<td><?php echo htmlspecialchars((string)($result_product_list["country_code"]), ENT_QUOTES, 'ISO-8859-1', false);?>&nbsp;<?php echo htmlspecialchars((string)($result_product_list["ms_mobile"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
													<td>
                                                        <?php
                                                        $storedPassword = $result_product_list['password'];
                                                        $decryptedPassword = '';
                                                        $passwordError = false;
                                                        try {
                                                            throw new Exception('hidden'); // passwords are hashed and can no longer be displayed
                                                        } catch (Exception $e) {
                                                            if (strlen($storedPassword) < 50) {
                                                                $passwordError = true;
                                                            } else {
                                                                $passwordError = true;
                                                            }
                                                        }
                                                        if ($passwordError) {
                                                            femi_password_hidden_cell('marketing_staff', $result_product_list['id']);
                                                        } else {
                                                            $rowIdUnique = $result_product_list["id"];
                                                        ?>
                                                        <div class="password-container">
                                                            <span class="password-toggle" id="pwd-toggle-<?=$rowIdUnique?>" onclick="togglePassword(<?=$rowIdUnique?>)">
                                                                <i class="material-icons-outlined" id="pwd-icon-<?=$rowIdUnique?>" style="font-size:18px;">visibility_off</i>
                                                                <span class="password-text" id="pwd-text-<?=$rowIdUnique?>">••••••</span>
                                                            </span>
                                                            <button onclick="copyPassword('<?=htmlspecialchars($decryptedPassword, ENT_QUOTES)?>', <?=$rowIdUnique?>)" class="copy-btn" title="Copy password">
                                                                <i class="material-icons-outlined">content_copy</i>
                                                            </button>
                                                            <input type="hidden" id="pwd-value-<?=$rowIdUnique?>" value="<?=htmlspecialchars($decryptedPassword, ENT_QUOTES)?>">
                                                        </div>
                                                        <?php } ?>
                                                        </td>
													<td><?php echo htmlspecialchars((string)($result_product_list["ms_email"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
													<td><?php echo htmlspecialchars((string)($result_product_list["ms_address"]), ENT_QUOTES, 'ISO-8859-1', false);?></td>
													
													<td>
													<?php
													$msTeamLevelId = (int)($result_product_list['team_level_id'] ?? 0);
													if ($msTeamLevelId && isset($teamLevelMap[$msTeamLevelId])) {
														echo htmlspecialchars($teamLevelMap[$msTeamLevelId]);
													} else {
														echo '<span class="text-muted">-</span>';
													}
													?>
													</td>
													<?php $msIsActive = (($result_product_list['account_status'] ?? 'active') === 'active'); ?>
													<td>
													    <?php if ($msIsActive): ?>
													        <span class="badge-active">Active</span>
													    <?php else: ?>
													        <span class="badge-inactive">Inactive</span>
													    <?php endif; ?>
													</td>
																										<td>
													    <div class="actions-group">
													        <?php if ($canEditMs): ?><a href="ms_edit.php?prid=<?php echo $product_id;?>" class="action-link" title="Edit"><i class="material-icons-outlined" style="font-size:17px;color:#667eea;">edit</i></a><?php endif; ?>
													        <?php if ($canEditMs): ?><button type="button" class="action-link toggle-ms-status-btn" title="<?php echo $msIsActive ? 'Deactivate' : 'Activate'; ?>" data-id="<?php echo $product_id;?>" data-status="<?php echo $msIsActive ? 1 : 0;?>" data-name="<?php echo htmlspecialchars((string)($result_product_list['ms_name']), ENT_QUOTES);?>"><i class="material-icons-outlined" style="font-size:17px;color:<?php echo $msIsActive ? '#10b981' : '#9ca3af';?>;">power_settings_new</i></button><?php endif; ?>
													        <?php if ($canDeleteMs): ?><a href="ms_delete.php?prid=<?php echo $product_id;?>" class="action-link delete" title="Delete" onclick="return confirm('You want to delete confirm?');"><i class="material-icons-outlined" style="font-size:17px;color:#ef4444;">delete_outline</i></a><?php endif; ?>
													    </div>
													</td>
                                                </tr>
                                           
										<?php }?>
										
										 </tbody>
                                        </table>
                                    </div>
									</div>
                                </div>
                                
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Javascripts -->
    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/plugins/highlight/highlight.pack.js"></script>
    <script src="../../assets/plugins/datatables/datatables.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script src="../../assets/js/pages/datatables.js"></script>
    
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
    var MS_CSRF_TOKEN = '<?php echo htmlspecialchars((string)($_SESSION['csrf_token']), ENT_QUOTES, 'ISO-8859-1', false); ?>';
    $(document).on('click', '.toggle-ms-status-btn', function () {
        var $btn      = $(this);
        var id        = $btn.data('id');
        var name      = $btn.data('name');
        var curStatus = parseInt($btn.data('status'));
        var newStatus = curStatus === 1 ? 0 : 1;
        var action    = newStatus === 1 ? 'Activate' : 'Deactivate';

        if (!confirm(action + ' "' + name + '"?')) return;

        $.post('toggle-ms-status.php', {
            csrf_token: MS_CSRF_TOKEN, id: id, status: newStatus
        }, function (res) {
            if (!res.success) { alert('Failed. Please try again.'); return; }
            $btn.data('status', res.new_status);
            var $icon = $btn.find('i');
            if (res.new_status === 1) {
                $icon.css('color', '#10b981');
                $btn.attr('title', 'Deactivate');
            } else {
                $icon.css('color', '#9ca3af');
                $btn.attr('title', 'Activate');
            }
            var $badge = $btn.closest('tr').find('.badge-active, .badge-inactive');
            if (res.new_status === 1) {
                $badge.removeClass('badge-inactive').addClass('badge-active').text('Active');
            } else {
                $badge.removeClass('badge-active').addClass('badge-inactive').text('Inactive');
            }
        }, 'json').fail(function () { alert('Request failed. Please try again.'); });
    });
    function togglePassword(userId) {
        const icon = document.getElementById('pwd-icon-' + userId);
        const text = document.getElementById('pwd-text-' + userId);
        const value = document.getElementById('pwd-value-' + userId).value;
        if (text.textContent === '••••••') {
            text.textContent = value;
            icon.textContent = 'visibility';
        } else {
            text.textContent = '••••••';
            icon.textContent = 'visibility_off';
        }
    }
    function copyPassword(password, userId) {
        const tempInput = document.createElement('input');
        tempInput.value = password;
        document.body.appendChild(tempInput);
        tempInput.select();
        document.execCommand('copy');
        document.body.removeChild(tempInput);
        Swal.fire({ icon:'success', title:'Copied!', text:'Password copied to clipboard', timer:1500, showConfirmButton:false, toast:true, position:'top-end' });
    }
    </script>
</body>

</html>

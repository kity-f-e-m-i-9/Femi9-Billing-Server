<?php
include("checksession.php");
include("config.php");
error_reporting(0);

$title = "Dashboard";

$products = stockKeeperListProducts($db_conn, $stockKeeperUserID);
$totalProducts = count($products);
$lowStockProducts = array_values(array_filter($products, fn($p) => (int)$p['low_stock'] === 1 && (int)$p['is_active'] === 1));

$recentStmt = $db_conn->prepare("
    SELECT l.entry_type, l.qty, l.qty_before, l.qty_after, l.note, l.created_at, p.name AS product_name
    FROM stock_keeper_stock_log l
    JOIN stock_keeper_products p ON p.id = l.product_id
    WHERE p.stock_keeper_user_id = ?
    ORDER BY l.created_at DESC
    LIMIT 10
");
$recentStmt->bind_param('i', $stockKeeperUserID);
$recentStmt->execute();
$recentEntries = $recentStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$recentStmt->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo $title;?> : <?php echo $business_name;?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .sk-wrap { max-width: 1100px; margin: 24px auto; padding: 0 14px; }
        .sk-stat-row { display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
        .sk-stat { flex: 1; min-width: 180px; background: #fff; border-radius: 12px; padding: 18px; border: 1px solid #eef0f2; }
        .sk-stat h3 { font-size: 26px; font-weight: 700; margin: 0 0 4px; }
        .sk-stat p { margin: 0; color: #64748b; font-size: 13px; text-transform: uppercase; letter-spacing: .3px; }
        .sk-card { background: #fff; border-radius: 12px; padding: 20px; border: 1px solid #eef0f2; margin-bottom: 20px; }
        .sk-alert-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #fee2e2; }
        .sk-alert-row:last-child { border-bottom: none; }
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
                    <div class="sk-wrap">
                        <h1 style="font-size:20px;margin-bottom:16px;">Stock Keeper Dashboard</h1>

                        <div class="sk-stat-row">
                            <div class="sk-stat">
                                <h3><?php echo $totalProducts; ?></h3>
                                <p>Total Products</p>
                            </div>
                            <div class="sk-stat" style="<?php echo $lowStockProducts ? 'background:#fef2f2;border-color:#fecaca;' : ''; ?>">
                                <h3 style="<?php echo $lowStockProducts ? 'color:#b91c1c;' : ''; ?>"><?php echo count($lowStockProducts); ?></h3>
                                <p>Low Stock Alerts</p>
                            </div>
                        </div>

                        <?php if ($lowStockProducts): ?>
                        <div class="sk-card" style="border-color:#fecaca;background:#fffafa;">
                            <h6 style="font-weight:700;margin-bottom:8px;color:#b91c1c;">
                                <i class="material-icons-two-tone" style="vertical-align:middle;color:#b91c1c;">warning</i>
                                Minimum Quantity Reached
                            </h6>
                            <?php foreach ($lowStockProducts as $p): ?>
                            <div class="sk-alert-row">
                                <div>
                                    <strong><?php echo htmlspecialchars($p['name']); ?></strong>
                                    <span style="color:#64748b;"> &mdash; closing stock <?php echo rtrim(rtrim(number_format((float)$p['closing_qty'], 2), '0'), '.'); ?> <?php echo htmlspecialchars($p['unit']); ?></span>
                                </div>
                                <span class="badge bg-danger">Min: <?php echo rtrim(rtrim(number_format((float)$p['min_qty'], 2), '0'), '.'); ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <div class="sk-card">
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                                <h6 style="font-weight:700;margin:0;">Recent Stock Entries</h6>
                                <a href="stock-entry.php" class="btn btn-sm btn-primary">+ Add / Use Stock</a>
                            </div>
                            <div style="overflow-x:auto;">
                            <table class="table">
                                <thead><tr><th>Product</th><th>Type</th><th>Qty</th><th>Before &rarr; After</th><th>Note</th><th>Date</th></tr></thead>
                                <tbody>
                                <?php foreach ($recentEntries as $e): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($e['product_name']); ?></td>
                                    <td><span class="badge <?php echo $e['entry_type']==='input'?'bg-success':'bg-warning text-dark'; ?>"><?php echo ucfirst($e['entry_type']); ?></span></td>
                                    <td><?php echo rtrim(rtrim(number_format((float)$e['qty'], 2), '0'), '.'); ?></td>
                                    <td><?php echo rtrim(rtrim(number_format((float)$e['qty_before'], 2), '0'), '.'); ?> &rarr; <?php echo rtrim(rtrim(number_format((float)$e['qty_after'], 2), '0'), '.'); ?></td>
                                    <td><?php echo htmlspecialchars($e['note'] ?? '—'); ?></td>
                                    <td><?php echo date('d-M-Y h:i A', strtotime($e['created_at'])); ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($recentEntries)): ?><tr><td colspan="6" class="text-muted text-center">No stock entries yet.</td></tr><?php endif; ?>
                                </tbody>
                            </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
</body>
</html>

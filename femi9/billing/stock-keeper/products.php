<?php
include("checksession.php");
include("config.php");
error_reporting(0);

$title = "Products";
$errorMessage = '';
$successMessage = '';

if (isset($_POST['add_product'])) {
    $name = trim($_POST['name'] ?? '');
    $unit = trim($_POST['unit'] ?? '') ?: 'pcs';
    $minQty = (float)($_POST['min_qty'] ?? 0);
    $openingQty = (float)($_POST['opening_qty'] ?? 0);

    if ($name === '') {
        $errorMessage = 'Product name is required.';
    } elseif ($minQty < 0 || $openingQty < 0) {
        $errorMessage = 'Quantities cannot be negative.';
    } else {
        $ins = $db_conn->prepare("INSERT INTO stock_keeper_products (stock_keeper_user_id, name, unit, min_qty, closing_qty) VALUES (?, ?, ?, ?, ?)");
        $ins->bind_param('issdd', $stockKeeperUserID, $name, $unit, $minQty, $openingQty);
        $ins->execute();
        $newProductId = $ins->insert_id;
        $ins->close();

        if ($openingQty > 0) {
            $note = 'Opening stock';
            $ins2 = $db_conn->prepare("INSERT INTO stock_keeper_stock_log (product_id, entry_type, qty, qty_before, qty_after, note, created_by) VALUES (?, 'input', ?, 0, ?, ?, ?)");
            $ins2->bind_param('iddsi', $newProductId, $openingQty, $openingQty, $note, $stockKeeperUserID);
            $ins2->execute();
            $ins2->close();
        }
        $successMessage = 'Product added.';
    }
}

if (isset($_POST['update_min_qty'])) {
    $productId = (int)$_POST['product_id'];
    $minQty = (float)($_POST['min_qty'] ?? 0);
    if ($minQty < 0) {
        $errorMessage = 'Minimum quantity cannot be negative.';
    } else {
        $upd = $db_conn->prepare("UPDATE stock_keeper_products SET min_qty = ? WHERE id = ? AND stock_keeper_user_id = ?");
        $upd->bind_param('dii', $minQty, $productId, $stockKeeperUserID);
        $upd->execute();
        $upd->close();
        $successMessage = 'Minimum quantity updated.';
    }
}

if (isset($_POST['toggle_active'])) {
    $productId = (int)$_POST['product_id'];
    $newActive = $_POST['toggle_active'] === '1' ? 1 : 0;
    $upd = $db_conn->prepare("UPDATE stock_keeper_products SET is_active = ? WHERE id = ? AND stock_keeper_user_id = ?");
    $upd->bind_param('iii', $newActive, $productId, $stockKeeperUserID);
    $upd->execute();
    $upd->close();
    header("Location: products.php");
    exit;
}

$products = stockKeeperListProducts($db_conn, $stockKeeperUserID);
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
        .sk-card { background: #fff; border-radius: 12px; padding: 20px; border: 1px solid #eef0f2; margin-bottom: 20px; }
        .low-row { background: #fff5f5; }
        .minqty-form { display: flex; gap: 6px; align-items: center; }
        .minqty-form input { width: 90px; }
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
                        <h1 style="font-size:20px;margin-bottom:16px;"><?php echo $title;?></h1>

                        <?php if ($successMessage): ?><div class="alert alert-success"><?=htmlspecialchars($successMessage)?></div><?php endif; ?>
                        <?php if ($errorMessage): ?><div class="alert alert-danger"><?=htmlspecialchars($errorMessage)?></div><?php endif; ?>

                        <div class="sk-card">
                            <h6 style="font-weight:700;margin-bottom:12px;">Add Product</h6>
                            <form method="post" class="row g-2">
                                <div class="col-md-4"><input type="text" name="name" class="form-control" placeholder="Product Name" required></div>
                                <div class="col-md-2"><input type="text" name="unit" class="form-control" placeholder="Unit (pcs, box..)" value="pcs"></div>
                                <div class="col-md-2"><input type="number" step="0.01" min="0" name="opening_qty" class="form-control" placeholder="Opening Stock"></div>
                                <div class="col-md-2"><input type="number" step="0.01" min="0" name="min_qty" class="form-control" placeholder="Minimum Qty"></div>
                                <div class="col-md-2"><button type="submit" name="add_product" class="btn btn-primary w-100">Add Product</button></div>
                            </form>
                        </div>

                        <div class="sk-card">
                            <h6 style="font-weight:700;margin-bottom:12px;">Product List</h6>
                            <div style="overflow-x:auto;">
                            <table class="table">
                                <thead><tr><th>Product</th><th>Unit</th><th>Closing Stock</th><th>Minimum Qty</th><th>Status</th><th>Active</th></tr></thead>
                                <tbody>
                                <?php foreach ($products as $p): ?>
                                <tr class="<?php echo $p['low_stock'] ? 'low-row' : ''; ?>">
                                    <td><?php echo htmlspecialchars($p['name']); ?></td>
                                    <td><?php echo htmlspecialchars($p['unit']); ?></td>
                                    <td><strong><?php echo rtrim(rtrim(number_format((float)$p['closing_qty'], 2), '0'), '.'); ?></strong></td>
                                    <td>
                                        <form method="post" class="minqty-form">
                                            <input type="hidden" name="product_id" value="<?php echo (int)$p['id']; ?>">
                                            <input type="number" step="0.01" min="0" name="min_qty" value="<?php echo htmlspecialchars((string)$p['min_qty']); ?>" class="form-control form-control-sm">
                                            <button type="submit" name="update_min_qty" class="btn btn-sm btn-outline-secondary">Save</button>
                                        </form>
                                    </td>
                                    <td>
                                        <?php if ($p['low_stock']): ?>
                                        <span class="badge bg-danger">Low Stock</span>
                                        <?php else: ?>
                                        <span class="badge bg-success">OK</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <form method="post">
                                            <input type="hidden" name="product_id" value="<?php echo (int)$p['id']; ?>">
                                            <input type="hidden" name="toggle_active" value="<?php echo $p['is_active'] ? '0' : '1'; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary"><?php echo $p['is_active'] ? 'Deactivate' : 'Activate'; ?></button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($products)): ?><tr><td colspan="6" class="text-muted text-center">No products yet.</td></tr><?php endif; ?>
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

<?php
include("checksession.php");
include("config.php");
error_reporting(0);

$title = "Add / Use Stock";
$errorMessage = '';
$successMessage = '';

if (isset($_POST['save_entry'])) {
    $productId = (int)($_POST['product_id'] ?? 0);
    $entryType = ($_POST['entry_type'] ?? '') === 'used' ? 'used' : 'input';
    $qty = (float)($_POST['qty'] ?? 0);
    $note = trim($_POST['note'] ?? '');

    if ($productId <= 0) {
        $errorMessage = 'Choose a product.';
    } else {
        $err = stockKeeperRecordEntry($db_conn, $stockKeeperUserID, $productId, $entryType, $qty, $note, $stockKeeperUserID);
        if ($err) {
            $errorMessage = $err;
        } else {
            $successMessage = ($entryType === 'input' ? 'Stock added.' : 'Usage recorded.') . ' Closing stock updated.';
        }
    }
}

$products = stockKeeperListProducts($db_conn, $stockKeeperUserID);
$activeProducts = array_values(array_filter($products, fn($p) => (int)$p['is_active'] === 1));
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
        .sk-wrap { max-width: 720px; margin: 24px auto; padding: 0 14px; }
        .sk-card { background: #fff; border-radius: 12px; padding: 20px; border: 1px solid #eef0f2; margin-bottom: 20px; }
        .entry-type-toggle { display: flex; gap: 10px; margin-bottom: 16px; }
        .entry-type-toggle label { flex: 1; text-align: center; padding: 10px; border: 2px solid #e2e8f0; border-radius: 8px; cursor: pointer; font-weight: 600; }
        .entry-type-toggle input { display: none; }
        .entry-type-toggle input:checked + span { color: #fff; }
        .entry-type-toggle label.input-label input:checked ~ span { }
        .et-input input:checked + .et-pill { background: #16a34a; color:#fff; border-color:#16a34a; }
        .et-used input:checked + .et-pill { background: #d97706; color:#fff; border-color:#d97706; }
        .et-pill { display:block; }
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
                            <?php if (empty($activeProducts)): ?>
                            <p class="text-muted">No products yet — <a href="products.php">add a product first</a>.</p>
                            <?php else: ?>
                            <form method="post">
                                <label class="form-label fw-bold">Entry Type</label>
                                <div class="entry-type-toggle">
                                    <label class="et-input" style="border:none;padding:0;">
                                        <input type="radio" name="entry_type" value="input" checked>
                                        <span class="et-pill" style="border:2px solid #e2e8f0;border-radius:8px;padding:10px;">Input (Add Stock)</span>
                                    </label>
                                    <label class="et-used" style="border:none;padding:0;">
                                        <input type="radio" name="entry_type" value="used">
                                        <span class="et-pill" style="border:2px solid #e2e8f0;border-radius:8px;padding:10px;">Used</span>
                                    </label>
                                </div>

                                <label class="form-label">Product</label>
                                <select name="product_id" class="form-control mb-3" required>
                                    <option value="">Select product</option>
                                    <?php foreach ($activeProducts as $p): ?>
                                    <option value="<?php echo (int)$p['id']; ?>">
                                        <?php echo htmlspecialchars($p['name']); ?> (closing: <?php echo rtrim(rtrim(number_format((float)$p['closing_qty'], 2), '0'), '.'); ?> <?php echo htmlspecialchars($p['unit']); ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>

                                <label class="form-label">Quantity</label>
                                <input type="number" step="0.01" min="0.01" name="qty" class="form-control mb-3" required>

                                <label class="form-label">Note (optional)</label>
                                <input type="text" name="note" class="form-control mb-3" placeholder="e.g. purchase invoice no, reason for use">

                                <button type="submit" name="save_entry" class="btn btn-primary w-100">Save Entry</button>
                            </form>
                            <?php endif; ?>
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

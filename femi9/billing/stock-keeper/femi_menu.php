<div class="app-menu">
    <ul class="accordion-menu">

        <li>
            <a href="dashboard.php"><i class="material-icons-two-tone">dashboard</i>Dashboard</a>
        </li>

        <li>
            <a href="products.php">
                <i class="material-icons-two-tone">inventory_2</i>Products
                <?php if (!empty($stockKeeperLowStockCount)): ?>
                <span class="badge bg-danger" style="margin-left:6px;"><?php echo (int)$stockKeeperLowStockCount; ?></span>
                <?php endif; ?>
            </a>
        </li>

        <li>
            <a href="stock-entry.php"><i class="material-icons-two-tone">inventory</i>Add / Use Stock</a>
        </li>

        <li>
            <a href=""><i class="material-icons-two-tone">security</i>Security<i class="material-icons has-sub-menu">keyboard_arrow_right</i></a>
            <ul class="sub-menu">
                <li><a href="change-password.php">Change Password</a></li>
                <li><a href="logout.php" onclick="return confirm('You want to logout confirm?');">Logout</a></li>
            </ul>
        </li>

    </ul>
</div>

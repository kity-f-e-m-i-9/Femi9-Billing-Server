<?php
/**
 * Isolated product + stock tables for the Stock Keeper login only.
 *
 * Deliberately NOT the shared `products`/`stock`/`stock_ledger` tables —
 * the user's explicit requirement is that a product added here must never
 * be visible to TP/CP/DM/any other login, so this keeps its own separate
 * catalog and ledger instead of plugging into StockService's
 * STOCK_MAINTAINING_TYPES (which is for entity-to-entity transfers).
 *
 * closing_qty on stock_keeper_products is a running cached balance
 * (input adds, used subtracts), updated inside the same transaction as
 * each stock_keeper_stock_log row so the two never drift apart.
 */
function ensureStockKeeperStockTables(mysqli $db): void
{
    $db->query("
        CREATE TABLE IF NOT EXISTS stock_keeper_products (
          id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          stock_keeper_user_id INT NOT NULL,
          name VARCHAR(255) NOT NULL,
          unit VARCHAR(50) NOT NULL DEFAULT 'pcs',
          min_qty DECIMAL(12,2) NOT NULL DEFAULT 0,
          closing_qty DECIMAL(12,2) NOT NULL DEFAULT 0,
          is_active TINYINT(1) NOT NULL DEFAULT 1,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          KEY idx_skp_user (stock_keeper_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");

    $db->query("
        CREATE TABLE IF NOT EXISTS stock_keeper_stock_log (
          id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          product_id INT NOT NULL,
          entry_type ENUM('input','used') NOT NULL,
          qty DECIMAL(12,2) NOT NULL,
          qty_before DECIMAL(12,2) NOT NULL,
          qty_after DECIMAL(12,2) NOT NULL,
          note VARCHAR(255) NULL,
          created_by INT NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_sksl_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
}

/** Products belonging to this Stock Keeper login, with a live low_stock flag. */
function stockKeeperListProducts(mysqli $db, int $stockKeeperUserId): array
{
    $stmt = $db->prepare("
        SELECT id, name, unit, min_qty, closing_qty, is_active,
               (min_qty > 0 AND closing_qty <= min_qty) AS low_stock
        FROM stock_keeper_products
        WHERE stock_keeper_user_id = ?
        ORDER BY name
    ");
    $stmt->bind_param('i', $stockKeeperUserId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Count of this login's own products currently at/under their min qty (min_qty must be set, i.e. > 0). */
function stockKeeperLowStockCount(mysqli $db, int $stockKeeperUserId): int
{
    $stmt = $db->prepare("
        SELECT COUNT(*) AS c FROM stock_keeper_products
        WHERE stock_keeper_user_id = ? AND is_active = 1 AND min_qty > 0 AND closing_qty <= min_qty
    ");
    $stmt->bind_param('i', $stockKeeperUserId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['c'] ?? 0);
}

/**
 * Records one Input or Used entry and updates the product's cached
 * closing_qty, inside a single transaction. Returns an error string, or
 * null on success.
 */
function stockKeeperRecordEntry(mysqli $db, int $stockKeeperUserId, int $productId, string $entryType, float $qty, string $note, int $createdBy): ?string
{
    if (!in_array($entryType, ['input', 'used'], true)) {
        return 'Invalid entry type.';
    }
    if ($qty <= 0) {
        return 'Quantity must be greater than zero.';
    }

    $db->begin_transaction();
    try {
        $stmt = $db->prepare("SELECT closing_qty FROM stock_keeper_products WHERE id = ? AND stock_keeper_user_id = ? FOR UPDATE");
        $stmt->bind_param('ii', $productId, $stockKeeperUserId);
        $stmt->execute();
        $product = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$product) {
            $db->rollback();
            return 'Product not found.';
        }

        $before = (float)$product['closing_qty'];
        $after = $entryType === 'input' ? ($before + $qty) : ($before - $qty);

        if ($entryType === 'used' && $after < 0) {
            $db->rollback();
            return 'Used quantity cannot exceed the current closing stock (' . $before . ').';
        }

        $upd = $db->prepare("UPDATE stock_keeper_products SET closing_qty = ? WHERE id = ?");
        $upd->bind_param('di', $after, $productId);
        $upd->execute();
        $upd->close();

        $noteOrNull = $note !== '' ? $note : null;
        $ins = $db->prepare("INSERT INTO stock_keeper_stock_log (product_id, entry_type, qty, qty_before, qty_after, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $ins->bind_param('isdddsi', $productId, $entryType, $qty, $before, $after, $noteOrNull, $createdBy);
        $ins->execute();
        $ins->close();

        $db->commit();
        return null;
    } catch (Throwable $e) {
        $db->rollback();
        return 'Could not save entry: ' . $e->getMessage();
    }
}

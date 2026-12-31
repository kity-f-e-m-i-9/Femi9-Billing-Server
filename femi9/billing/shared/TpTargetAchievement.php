<?php
/**
 * Tracks when a TP's total company-approved advance payment first reaches
 * their Firka's target amount, and decides whether to show the "Congrats,
 * you completed your target!" popup — on the achieved day itself AND the
 * day right after (2 eligible days total), capped at 3 dashboard loads
 * PER day. 2026-12-28, user-requested; revised same day after the first
 * version only popped the day after (not the achieved day itself), which
 * missed TPs who had already blown past their target before this feature
 * shipped — now the achieved day shows the popup too.
 *
 * "Achieved" = SUM(tp_advance_payments.amount) for the TP (these rows only
 * ever get inserted by company/super-stockist approval actions, so every
 * row here is already an approved advance) >= the TP's own target_amount
 * (territory_partner_locations -> partner_location_nodes, same figure
 * dashboard.php's own $totalTarget already computes).
 *
 * A target-amount change (company revises the Firka's target) starts a
 * fresh achievement episode — the lookup is keyed on the exact target
 * value, not just the TP, so re-achieving a higher target later pops again.
 */

function tpEnsureTargetAchievementTable(mysqli $db): void
{
    $db->query("
        CREATE TABLE IF NOT EXISTS tp_target_achievements (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
          territory_partner_id INT UNSIGNED NOT NULL,
          target_amount DECIMAL(12,2) NOT NULL,
          achieved_amount DECIMAL(12,2) NOT NULL,
          achieved_date DATE NOT NULL,
          last_popup_date DATE NULL,
          popup_shown_count INT UNSIGNED NOT NULL DEFAULT 0,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_tta_tp_target (territory_partner_id, target_amount)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");

    // Self-migrating for a table created before last_popup_date existed
    // (the first version of this feature, achieved-day-only popup window).
    $col = $db->query("SHOW COLUMNS FROM tp_target_achievements LIKE 'last_popup_date'");
    if ($col && $col->num_rows === 0) {
        $db->query("ALTER TABLE tp_target_achievements ADD COLUMN last_popup_date DATE NULL AFTER achieved_date");
    }
}

/**
 * Call once per TP dashboard load, after the TP's own $totalTarget is
 * computed. Returns null when nothing should pop this load, otherwise
 * ['target_amount' => float, 'achieved_amount' => float] for the modal text.
 */
function tpCheckTargetAchievementPopup(mysqli $db, int $tpId, float $targetAmount): ?array
{
    if ($targetAmount <= 0) {
        return null;
    }

    tpEnsureTargetAchievementTable($db);

    $paidStmt = mysqli_prepare($db,
        "SELECT COALESCE(SUM(amount), 0) AS total FROM tp_advance_payments
         WHERE territory_partner_id = ? AND deleted_at IS NULL"
    );
    mysqli_stmt_bind_param($paidStmt, "i", $tpId);
    mysqli_stmt_execute($paidStmt);
    $achievedAmount = (float)(mysqli_stmt_get_result($paidStmt)->fetch_assoc()['total'] ?? 0);
    mysqli_stmt_close($paidStmt);

    if ($achievedAmount < $targetAmount) {
        return null;
    }

    $today = date('Y-m-d');

    $findStmt = mysqli_prepare($db,
        "SELECT id, achieved_date, last_popup_date, popup_shown_count FROM tp_target_achievements
         WHERE territory_partner_id = ? AND target_amount = ?
         ORDER BY achieved_date DESC LIMIT 1"
    );
    mysqli_stmt_bind_param($findStmt, "id", $tpId, $targetAmount);
    mysqli_stmt_execute($findStmt);
    $row = mysqli_stmt_get_result($findStmt)->fetch_assoc();
    mysqli_stmt_close($findStmt);

    if (!$row) {
        // First time crossing this exact target amount — today is day 1 of
        // the 2-day popup window (today + tomorrow), so it pops right away.
        $insStmt = mysqli_prepare($db,
            "INSERT INTO tp_target_achievements
                (territory_partner_id, target_amount, achieved_amount, achieved_date, last_popup_date, popup_shown_count)
             VALUES (?, ?, ?, ?, ?, 1)"
        );
        mysqli_stmt_bind_param($insStmt, "iddss", $tpId, $targetAmount, $achievedAmount, $today, $today);
        mysqli_stmt_execute($insStmt);
        mysqli_stmt_close($insStmt);

        return [
            'target_amount' => $targetAmount,
            'achieved_amount' => $achievedAmount,
        ];
    }

    $achievedDate = $row['achieved_date'];
    $dayAfter = date('Y-m-d', strtotime($achievedDate . ' +1 day'));
    if ($today !== $achievedDate && $today !== $dayAfter) {
        return null;
    }

    $shownCount = (int)$row['popup_shown_count'];
    if ($row['last_popup_date'] !== $today) {
        $shownCount = 0; // a new day within the 2-day window — counter resets
    }
    if ($shownCount >= 3) {
        return null;
    }

    $shownCount++;
    $updStmt = mysqli_prepare($db, "UPDATE tp_target_achievements SET last_popup_date = ?, popup_shown_count = ? WHERE id = ?");
    $rowId = (int)$row['id'];
    mysqli_stmt_bind_param($updStmt, "sii", $today, $shownCount, $rowId);
    mysqli_stmt_execute($updStmt);
    mysqli_stmt_close($updStmt);

    return [
        'target_amount' => $targetAmount,
        'achieved_amount' => $achievedAmount,
    ];
}

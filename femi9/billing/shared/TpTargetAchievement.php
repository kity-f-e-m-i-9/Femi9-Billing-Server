<?php
/**
 * Tracks when a TP's THIS-MONTH company-approved advance payment first
 * reaches their Firka's (monthly) target amount, and decides whether to
 * show the "Congrats, you completed your target!" popup — on the achieved
 * day itself AND the day right after (2 eligible days total), capped at 3
 * dashboard loads PER day. 2026-12-28, user-requested; revised same day
 * after the first version only popped the day after (not the achieved day
 * itself), which missed TPs who had already blown past their target before
 * this feature shipped — now the achieved day shows the popup too.
 *
 * "Achieved" = SUM(tp_advance_payments.amount) for the TP WITH payment_date
 * IN THE CURRENT CALENDAR MONTH (these rows only ever get inserted by
 * company/super-stockist approval actions, so every row here is already an
 * approved advance) >= the TP's own target_amount (territory_partner_locations
 * -> partner_location_nodes, same figure dashboard.php's own $totalTarget
 * already computes — a monthly figure).
 *
 * 2026-12-31 fix: this used to sum the TP's LIFETIME advance total against
 * one month's target, so it fired almost immediately for any TP who had
 * been active more than a month or two, regardless of how little they'd
 * actually paid THIS month — looked like "Target Achieved" next to a GBC
 * Chapter 5 card showing real multi-month purchase progress nowhere close.
 * Scoping to the current month fixes that, and the achievement episode is
 * now keyed on (TP, target amount, month) instead of just (TP, target
 * amount) — so hitting the same Firka's unchanged target again next month
 * pops the popup again, instead of being silently suppressed forever after
 * the first time.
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

    // Self-migrating: the month this achievement episode belongs to, so the
    // same (TP, target amount) pair can pop again next month instead of
    // being permanently suppressed by the first month it was ever hit.
    $col2 = $db->query("SHOW COLUMNS FROM tp_target_achievements LIKE 'period_month'");
    if ($col2 && $col2->num_rows === 0) {
        $db->query("ALTER TABLE tp_target_achievements ADD COLUMN period_month CHAR(7) NULL AFTER target_amount");
        // Backfill existing rows from their own achieved_date so old rows
        // keep working under the new key instead of all collapsing to NULL.
        $db->query("UPDATE tp_target_achievements SET period_month = DATE_FORMAT(achieved_date, '%Y-%m') WHERE period_month IS NULL");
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

    $monthStart = date('Y-m-01');
    $periodMonth = date('Y-m');

    $paidStmt = mysqli_prepare($db,
        "SELECT COALESCE(SUM(amount), 0) AS total FROM tp_advance_payments
         WHERE territory_partner_id = ? AND deleted_at IS NULL AND payment_date >= ?"
    );
    mysqli_stmt_bind_param($paidStmt, "is", $tpId, $monthStart);
    mysqli_stmt_execute($paidStmt);
    $achievedAmount = (float)(mysqli_stmt_get_result($paidStmt)->fetch_assoc()['total'] ?? 0);
    mysqli_stmt_close($paidStmt);

    if ($achievedAmount < $targetAmount) {
        return null;
    }

    $today = date('Y-m-d');

    $findStmt = mysqli_prepare($db,
        "SELECT id, achieved_date, last_popup_date, popup_shown_count FROM tp_target_achievements
         WHERE territory_partner_id = ? AND target_amount = ? AND period_month = ?
         ORDER BY achieved_date DESC LIMIT 1"
    );
    mysqli_stmt_bind_param($findStmt, "ids", $tpId, $targetAmount, $periodMonth);
    mysqli_stmt_execute($findStmt);
    $row = mysqli_stmt_get_result($findStmt)->fetch_assoc();
    mysqli_stmt_close($findStmt);

    if (!$row) {
        // First time crossing this exact target amount this month — today
        // is day 1 of the 2-day popup window (today + tomorrow).
        $insStmt = mysqli_prepare($db,
            "INSERT INTO tp_target_achievements
                (territory_partner_id, target_amount, period_month, achieved_amount, achieved_date, last_popup_date, popup_shown_count)
             VALUES (?, ?, ?, ?, ?, ?, 1)"
        );
        mysqli_stmt_bind_param($insStmt, "idsdss", $tpId, $targetAmount, $periodMonth, $achievedAmount, $today, $today);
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

// Month-by-month target-vs-advance-paid history for the "Target Achieved"
// widget/popup specifically — 2026-12-31, user-requested ("per month ku
// target atha achieve panna kattanum"), deliberately kept INDEPENDENT of
// GBC Chapter 5 (shared/GbcQualifier.php) per the user's explicit
// correction ("gb qualifier ku athukku samantham illai" — this has nothing
// to do with the GBC qualifier). Reuses tpFirkaMonthlyBreakdown() from
// shared/TpFirkaAssignmentLog.php for each month's own assignment-aware
// target (so a Firka only counts for the months this TP actually held it),
// but never touches GbcQualifier.php or its GBC_PROGRAM_FROM/TO window —
// this always runs over the last $monthsBack calendar months through the
// current month, regardless of whatever window the GBC program happens to
// be using.
function tpMonthlyAchievementHistory(mysqli $db_conn, int $tpId, int $monthsBack = 6): array {
    require_once __DIR__ . '/TpFirkaAssignmentLog.php';

    $months = [];
    $cursor = strtotime(date('Y-m-01', strtotime('-' . ($monthsBack - 1) . ' months')));
    $endTs  = strtotime(date('Y-m-01'));
    while ($cursor <= $endTs) {
        $months[] = ['ym' => date('Y-m', $cursor)];
        $cursor = strtotime('+1 month', $cursor);
    }

    $breakdown = tpFirkaMonthlyBreakdown($db_conn, $tpId, $months);

    $paidStmt = mysqli_prepare($db_conn,
        "SELECT COALESCE(SUM(amount), 0) AS total FROM tp_advance_payments
         WHERE territory_partner_id = ? AND deleted_at IS NULL AND payment_date >= ? AND payment_date < ?"
    );

    $history = [];
    foreach ($months as $m) {
        $ym = $m['ym'];
        $monthStart = $ym . '-01';
        $monthEnd = date('Y-m-01', strtotime($monthStart . ' +1 month'));

        $target = (float)($breakdown[$ym]['total'] ?? 0);

        mysqli_stmt_bind_param($paidStmt, "iss", $tpId, $monthStart, $monthEnd);
        mysqli_stmt_execute($paidStmt);
        $paid = (float)(mysqli_stmt_get_result($paidStmt)->fetch_assoc()['total'] ?? 0);

        $history[] = [
            'ym' => $ym,
            'label' => date('M Y', strtotime($monthStart)),
            'target' => $target,
            'paid' => $paid,
            'achieved' => $target > 0 && $paid >= $target,
        ];
    }
    mysqli_stmt_close($paidStmt);

    return $history;
}

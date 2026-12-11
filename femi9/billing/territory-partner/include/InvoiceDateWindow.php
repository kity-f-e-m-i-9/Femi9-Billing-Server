<?php
/**
 * Which invoice dates a Territory Partner may use: today and up to 2 days
 * back (3 days total), never in the previous month. The date pickers on
 * shop-invoice-add.php and customer-invoice-add.php apply the same window in
 * the browser; these functions are the server-side check on save and submit.
 */
const TP_INVOICE_BACKDATE_DAYS = 2;

/** [earliest, latest] allowed date today, as Y-m-d. */
function tpInvoiceDateWindow(): array
{
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
    $from  = max(
        $today->modify('-' . TP_INVOICE_BACKDATE_DAYS . ' days'),
        $today->modify('first day of this month')
    );
    return [$from->format('Y-m-d'), $today->format('Y-m-d')];
}

/** Whether $date (Y-m-d) may be given to a new or re-dated invoice. */
function tpInvoiceDateAllowed(string $date): bool
{
    [$from, $to] = tpInvoiceDateWindow();
    return $date >= $from && $date <= $to;
}

/** The invoice's stored date (Y-m-d), or '' if it does not exist yet. */
function tpInvoiceSavedDate(mysqli $db_conn, string $table, string $invId): string
{
    $table = $table === 'invoice' ? 'invoice' : 'user_invoice';
    $s = $db_conn->prepare("SELECT date FROM $table WHERE inv_id=? LIMIT 1");
    $s->bind_param('s', $invId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return substr((string)($row['date'] ?? ''), 0, 10);
}

/** An invoice has been submitted once it has a receipt or has moved stock. */
function tpInvoiceIsSubmitted(mysqli $db_conn, string $invId, int $tpId): bool
{
    $s = $db_conn->prepare(
        "SELECT 1 FROM receipt WHERE inv_id=? AND (payment_type IS NULL OR payment_type != 'credit_note') LIMIT 1"
    );
    $s->bind_param('s', $invId);
    $s->execute();
    $found = (bool)$s->get_result()->fetch_assoc();
    $s->close();
    if ($found) {
        return true;
    }

    $s = $db_conn->prepare(
        "SELECT 1 FROM territory_partner_stock_ledger
         WHERE territory_partner_id=? AND ref_type='tp_invoice' AND ref_id=? LIMIT 1"
    );
    $s->bind_param('is', $tpId, $invId);
    $s->execute();
    $found = (bool)$s->get_result()->fetch_assoc();
    $s->close();
    return $found;
}

/**
 * Whether the invoice may be saved or submitted with $date. A date inside the
 * window is always fine. An already-submitted invoice may also keep the date
 * it has, so older invoices can still be edited without being re-dated.
 */
function tpInvoiceDateOk(mysqli $db_conn, string $table, string $invId, string $date, int $tpId): bool
{
    if (tpInvoiceDateAllowed($date)) {
        return true;
    }
    return $date !== ''
        && $date === tpInvoiceSavedDate($db_conn, $table, $invId)
        && tpInvoiceIsSubmitted($db_conn, $invId, $tpId);
}

/** Message shown to the TP when a date is refused. */
function tpInvoiceDateError(): string
{
    [$from, $to] = tpInvoiceDateWindow();
    $show = static fn(string $d): string => date('d-m-Y', strtotime($d));
    $range = $from === $to ? $show($to) : $show($from) . ' to ' . $show($to);
    return "This invoice date is no longer allowed. Choose $range, press Save Date/Customer if the invoice is already created, then try again.";
}

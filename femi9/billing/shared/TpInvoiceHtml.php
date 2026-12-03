<?php
/**
 * Renders the #divToPrint TP-invoice markup shared by
 * company/tp-invoice-print.php (the logged-in Print page) and
 * company/tp-invoice-pdf.php (the no-login PDF endpoint used for WhatsApp
 * sharing) — both need byte-identical HTML so the shared PDF looks exactly
 * like what the company user already sees on screen.
 *
 * All business logic (DB queries, GST computation, totals) stays in
 * TpInvoiceData.php — this function only takes the already-computed values
 * and returns markup. It intentionally has no dependency on session/login
 * state, so it's safe to call from the no-login endpoint.
 *
 * $forPdf switches off the print-specific @media rules that only make sense
 * inside a live browser tab — dompdf doesn't evaluate @media queries the way
 * a real browser does, and they'd just be dead weight in the PDF's own
 * <style> block.
 *
 * $show_carton_cols is passed separately (not derived from $ctx) because the
 * PDF endpoint intentionally drops the Packs/Carton and Cartons columns even
 * when the live Print page shows them — same behavior the old iframe/
 * html2pdf WhatsApp flow had via the `?whatsapp=1` flag.
 *
 * Every font-family here is "arial,\"DejaVu Sans\"" — a fallback list, not
 * a switch to a different typeface. Real Arial has no ₹ (Rupee sign, U+20B9)
 * glyph at all, on any platform — that's not a dompdf limitation, browsers
 * hit the exact same gap and silently substitute a different installed
 * font for just that one character (standard font-fallback behavior),
 * which is invisible on screen but means the Print page was never
 * "pure Arial" to begin with. dompdf does the same substitution given the
 * same fallback list, so the PDF keeps Arial's (technically Helvetica's,
 * dompdf's built-in Arial-equivalent with matching metrics) character
 * widths for layout/wrapping — matching the Print page — and only drops
 * to DejaVu Sans for the handful of characters (₹) missing from it.
 */
function render_tp_invoice_html(array $ctx, bool $show_carton_cols, bool $forPdf = false, float $pdfScale = 1.0, float $pdfMarginMm = 6.0): string {
    extract($ctx, EXTR_SKIP);
    // Expected keys in $ctx: result_Invoice_Details, result_Godown,
    // invoice_items, TotalAMount123, Totalquantity123, totalgstamount,
    // hsn_totals, hsn_gst_totals, hsn_gst_pct, __inv_gst_pct,
    // TotalCartons123, has_carton_data, courier_charges, discount_amount,
    // grand_total, has_gst_product, invoice_heading, result (amount-in-
    // words), TAXresult (tax-amount-in-words), Currency_symbol, Currency_Name.

    // $pdfScale/$pdfMarginMm let tp-invoice-pdf.php's Paper size/Margins/
    // Scale dialog actually change the rendered PDF — same pattern as
    // ShopInvoiceHtml.php's render_shop_invoice_html().
    $px = function (float $basePx) use ($pdfScale): string {
        return round($basePx * $pdfScale, 1) . 'px';
    };

    ob_start();
    ?>
<style type="text/css">
/* box-sizing:border-box so .maincontainar's own 1px border sits INSIDE its
   declared 100% width instead of being added on top of it (the default
   content-box behavior). Without this, an inner width:100% table's own
   border-collapse right border lands a hair past where the outer div's
   border was meant to be, rendering as a faint doubled/misaligned line at
   the right edge — most visible where the invoice table runs long. */
.maincontainar{width:100%;height:auto;border:1px solid #000;box-sizing:border-box;}
.maincontainar hr{border-bottom:1px solid #000;}

#toptl{width:100%;padding:5px;font-family:arial,"DejaVu Sans";font-weight:bold;border-bottom:1px solid #000;text-align:center;font-size:22px;}

.second_containar{width:100%;}

#second_topvl{width:100%;padding:5px;font-family:arial,"DejaVu Sans";border-bottom:1px solid #000;border-collapse:collapse;}
#second_topvl td{padding:5px;}
#border_nbottom td{border-bottom:1px solid #000;}

.second_containar{width:100%;border-collapse:collapse;}
.second_containar td:nth-child(1){border-right:1px solid #000;padding:0px;}

#noneborder td{border:0px !important;font-family:arial,"DejaVu Sans";font-size:14px;line-height:20px;}

.item_list{width:100%;border-top:1px solid #000;border-collapse:collapse;font-family:arial,"DejaVu Sans";}
.item_list td{border-right:1px solid #000;padding:5px;font-size:14px;vertical-align:top;}
/* Last column's own border-right sits flush against .maincontainar's outer
   border (both are 1px solid #000 with no gap between them), so right-
   aligned numeric content (Amount, GST%, etc.) reads as crowding/overflowing
   the page edge, especially once the table is captured at full desktop
   width for the WhatsApp PDF share. Drop the redundant inner border and give
   the last column a bit of breathing room instead of a border-on-border. */
.item_list td:last-child{border-right:0;padding-right:8px;}
#bordervl td{border-bottom:1px solid #000;padding:5px;}
#rightlaign{text-align:right;}
#bottombordervl{border-top:1px solid #000;border-bottom:1px solid #000;}
.amount_word{font-family:arial,"DejaVu Sans";padding:4px;border-bottom:1px solid #000;}
.amount_payable{font-family:arial,"DejaVu Sans";padding:4px;border-bottom:1px solid #000;text-align:right;}

#bottom_bank{font-family:arial,"DejaVu Sans";width:100%;border-bottom:1px solid #000;}
#bottom_bank tr td:nth-child(1){border-right:1px solid #000;}
#bottom_bank table td{border:0px !important;}

#vlnotes{font-family:arial,"DejaVu Sans";width:100%;}
#vlnotes tr td:nth-child(1){border-right:1px solid #000;width:35%;}
#cmpname{font-size:17px;font-weight:bold;}
.cusdetaiis{margin-left:10px;font-family:arial,"DejaVu Sans";font-size:14px;line-height:20px;}
#shiippingaddress{margin-left:10px;font-family:arial,"DejaVu Sans";}
#pageno{font-family:arial,"DejaVu Sans";padding:20px 0px 20px 0px;}

#hsnsac{border-collapse:collapse;}
#hsnsac tr td{border:1px solid #000;}
#hsnsac tr td:nth-child(1){border-left:0px;}
#hsnsac tr td:nth-child(2){border-right:0px;}

#sealsign{border-collapse:collapse;}
#sealsign td{padding:3px;}
#sealsign tr:nth-child(1){border-top:1px solid #000;}
#sealsign tr td:nth-child(1){border-right:1px solid #000;}
<?php if (!$forPdf): ?>
.gst-hover-cell{cursor:pointer;border-bottom:1px dotted #000;}
#gstTipBox{position:fixed;z-index:9999;background:#111827;color:#fff;font-size:12.5px;line-height:1.7;padding:8px 12px;border-radius:6px;box-shadow:0 4px 14px rgba(0,0,0,.3);pointer-events:none;white-space:nowrap;display:none;font-family:arial,"DejaVu Sans";}
<?php endif; ?>
<?php if ($forPdf): ?>
/* dompdf renders a fixed A4 page with no viewport to shrink into, unlike a
   browser tab — the item table (with an extra carton column vs. the other
   invoice types) at the Print page's on-screen 14px/5px-padding sizing runs
   right up against (and on invoices with SGST/CGST rows, past) the page's
   usable width. Two changes fix this:
   1) @page margin shrunk from dompdf's ~0.5in default to 6mm, reclaiming
      real horizontal room for the table itself.
   2) Tightened font-size and cell padding on the item table specifically
      for the PDF, so every column stays readable while giving the table
      enough headroom that its own right border reliably lands inside the
      outer box border instead of crowding or clipping it. */
@page { margin: <?php echo $pdfMarginMm; ?>mm; }
.item_list td{font-size:<?php echo $px(11); ?>;padding:<?php echo $px(3); ?>;}
.item_list td:last-child{padding-right:<?php echo $px(6); ?>;}
#noneborder td{font-size:<?php echo $px(12); ?>;line-height:<?php echo $px(16); ?>;}
.cusdetaiis{font-size:<?php echo $px(12); ?>;line-height:<?php echo $px(16); ?>;margin:6px 0;}
#second_topvl td{padding:<?php echo $px(3); ?>;font-size:<?php echo $px(12); ?>;}
#hsnsac{font-size:<?php echo $px(11); ?>;}
#hsnsac td{padding:<?php echo $px(2); ?> <?php echo $px(4); ?>;}
#sealsign td{padding:<?php echo $px(2); ?>;font-size:<?php echo $px(12); ?>;}
#toptl{font-size:<?php echo $px(17); ?>;padding:<?php echo $px(3); ?>;}
.amount_word,.amount_payable{padding:<?php echo $px(2); ?>;font-size:<?php echo $px(12); ?>;}
#second_topvl td[height]{height:<?php echo $px(24); ?> !important;}
#shiippingaddress{margin:4px 0;font-size:<?php echo $px(12); ?>;}
hr{margin:3px 0;}
#divToPrint table{margin:0;}
<?php endif; ?>
<?php if (!$forPdf): ?>
/* Printing the page directly (window.print()) instead of the old popup
   window — hides everything except #divToPrint (wrapped around this markup
   by tp-invoice-print.php), same approach as shop-invoice-print.php. Also
   tightens sizes the same way the PDF does so a short invoice doesn't
   spill a couple of rows onto a near-empty second printed page. */
@media print {
    @page { margin: 6mm; } /* no size: here - keeps Chrome print dialog Layout/Paper size/More settings controls available */
    body * { visibility: hidden; }
    #divToPrint, #divToPrint * { visibility: visible; }
    #divToPrint { position: absolute; left: 0; top: 0; width: 100%; }
    #divToPrintScroll { overflow: visible !important; }
    .maincontainar { width: 100% !important; min-width: 0 !important; }

    .item_list td{font-size:11px;padding:3px;}
    .item_list td:last-child{padding-right:6px;}
    #noneborder td{font-size:12px;line-height:16px;}
    .cusdetaiis{font-size:12px;line-height:16px;margin:6px 0;}
    #second_topvl td{padding:3px;font-size:12px;}
    #hsnsac{font-size:11px;}
    #hsnsac td{padding:2px 4px;}
    #sealsign td{padding:2px;font-size:12px;}
    #toptl{font-size:17px;padding:3px;}
    .amount_word,.amount_payable{padding:2px;font-size:12px;}
    #second_topvl td[height]{height:24px !important;}
    #shiippingaddress{margin:4px 0;font-size:12px;}
    hr{margin:3px 0;}
    #divToPrint table{margin:0;}
}
<?php endif; ?>
</style>

<div class="maincontainar">

<table id="toptl">
<tr>
<td><?= $invoice_heading; ?></td>
</tr>
</table>

<!------INVOICE DETAILS----->
<table class="second_containar">
<tr valign="top">
<td width="50%">
<table id="noneborder">
<tr valign="top">
<td>
<?php if (empty($result_Invoice_Details['cp_gst_enabled']) && $result_Godown['logo'] != NULL): ?>
<img src="<?= $result_Godown['logo']; ?>" style="width:150px;margin-right:5px;"/>
<?php endif; ?>
</td>
<td valign="top">
<?php if (!empty($result_Invoice_Details['cp_gst_enabled'])): ?>
<?php
$cp = $result_Invoice_Details;
$cp_seller_parts = array_filter([
    $cp['cp_branch_line1'],
    $cp['cp_branch_line2'],
    implode(', ', array_filter([$cp['cp_branch_city'], $cp['cp_branch_district_full']])),
    implode(', ', array_filter([$cp['cp_branch_state'], $cp['cp_branch_country']])),
]);
?>
<span id="cmpname"><?= htmlspecialchars($result_Godown['gname']); ?></span><br/>
<?= implode('<br/>', array_map('htmlspecialchars', $cp_seller_parts)); ?><br/>
<?php if (!empty($result_Godown['gstin'])): ?><b>GSTIN/UIN :</b> <?= htmlspecialchars($result_Godown['gstin']); ?><br/><?php endif; ?>
<?php if (!empty($cp['cp_mobile'])): ?><b>Contact</b> : <?= htmlspecialchars($cp['cp_mobile']); ?><?php endif; ?>
<?php else: ?>
<span id="cmpname"><?= htmlspecialchars($result_Godown['gname']); ?></span><br/>
<?= htmlspecialchars($result_Godown['address_line1']); ?><br/>
<?= htmlspecialchars($result_Godown['address_line2']); ?><br/>
<b>GSTIN/UIN :</b> <?= htmlspecialchars($result_Godown['gstin']); ?><br/>
<b>State Name</b> : <?= htmlspecialchars($result_Godown['state']); ?> <b>Code</b> : <?= htmlspecialchars($result_Godown['state_code']); ?><br/>
<b>Contact</b> : <?= htmlspecialchars($result_Godown['contact']); ?><br/>
<b>Email</b> : <?= htmlspecialchars($result_Godown['email']); ?>
<?php endif; ?>
</td>
</tr>
</table>
<hr/>

<?php
$d = $result_Invoice_Details;
// Build delivery address lines — use the one-off address typed at PO time
// if the TP chose not to ship to their default registered address.
$useCustomDelivery = empty($d['use_default_delivery_address']) && !empty($d['custom_delivery_line1']);
$delivery_parts = $useCustomDelivery ? array_filter([
    $d['custom_delivery_line1'],
    $d['custom_delivery_line2'],
    implode(', ', array_filter([$d['custom_delivery_city'], $d['custom_delivery_district']])),
    implode(', ', array_filter([$d['custom_delivery_state'], $d['custom_delivery_country']])),
    !empty($d['custom_delivery_pincode']) ? 'Pincode: ' . $d['custom_delivery_pincode'] : '',
]) : array_filter([
    $d['delivery_line1'],
    $d['delivery_line2'],
    implode(', ', array_filter([$d['delivery_city'], $d['delivery_district']])),
    implode(', ', array_filter([$d['delivery_state'], $d['delivery_country']])),
    !empty($d['delivery_pincode']) ? 'Pincode: ' . $d['delivery_pincode'] : '',
]);
// Build billing address lines
$branch_parts = array_filter([
    $d['branch_line1'],
    $d['branch_line2'],
    implode(', ', array_filter([$d['branch_city'], $d['branch_district']])),
    implode(', ', array_filter([$d['branch_state'], $d['branch_country']])),
    !empty($d['branch_pincode']) ? 'Pincode: ' . $d['branch_pincode'] : '',
]);
?>
<p class="cusdetaiis">
Consignee (Ship to):<br/>
<?php if (!empty($d['tp_company_name'])): ?><b><?= htmlspecialchars($d['tp_company_name']); ?></b><br/><?php endif; ?>
<?= htmlspecialchars($d['tp_name']); ?><br/>
<?php if (!empty($d['tp_gstin'])): ?>GSTIN: <?= htmlspecialchars($d['tp_gstin']); ?><br/><?php endif; ?>
Mobile:&nbsp;<?= htmlspecialchars($d['tp_mobile']); ?><br/>
<?= implode('<br/>', array_map('htmlspecialchars', $delivery_parts)); ?>
</p>

<hr/>
<p class="cusdetaiis">
Buyer (Bill to):<br/>
<?php if (!empty($d['tp_company_name'])): ?><b><?= htmlspecialchars($d['tp_company_name']); ?></b><br/><?php endif; ?>
<?= htmlspecialchars($d['tp_name']); ?><br/>
<?php if (!empty($d['tp_gstin'])): ?>GSTIN: <?= htmlspecialchars($d['tp_gstin']); ?><br/><?php endif; ?>
Mobile:&nbsp;<?= htmlspecialchars($d['tp_mobile']); ?><br/>
<?= implode('<br/>', array_map('htmlspecialchars', $branch_parts)); ?>
</p>
</td>

<td valign="top">
<table id="second_topvl">
<tr id="border_nbottom">
<td>Invoice #<br/><b><?= htmlspecialchars($result_Invoice_Details['invoice_number']); ?></b> <?php $_invType = tpResolveProductType($result_Invoice_Details['product_type'] ?? null); ?><span style="font-size:10px;font-weight:700;padding:1px 6px;border-radius:8px;background:#eee;border:1px solid #ccc;"><?= htmlspecialchars(tpProductTypeLabel($_invType)); ?></span></td>
<td>Invoice Date:<br/><b><?= date("d M Y", strtotime($result_Invoice_Details['invoice_date'])); ?></b></td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Delivery Note<br/>&nbsp;</td>
<td>Mode/Terms of Payment<br/><b>Advance Payment</b></td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Reference No. &amp; Date<br/>&nbsp;</td>
<td>Other References<br/>&nbsp;</td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Buyer's Order No.<br/>&nbsp;</td>
<td>Dated<br/>&nbsp;</td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Dispatch Doc No.<br/>&nbsp;</td>
<td>Delivery Note Date<br/>&nbsp;</td>
</tr>
<tr id="border_nbottom" valign="top">
<td height="50">Dispatched through<br/>&nbsp;</td>
<td>Destination<br/>&nbsp;</td>
</tr>
</table>
<p id="shiippingaddress">
Terms of Delivery<br/>&nbsp;
</p>
</td>
</tr>
</table>

<!------ITEM DETAILS----->
<table class="item_list">
<tr id="bordervl">
<td>Sl No.</td>
<td>Description of Goods</td>
<td id="rightlaign">HSN/SAC</td>
<td id="rightlaign">Quantity</td>
<?php if ($show_carton_cols): ?>
<td id="rightlaign">Packs/Carton</td>
<td id="rightlaign">Cartons</td>
<?php endif; ?>
<td id="rightlaign">MRP</td>
<td id="rightlaign">Rate (Excl. Tax)</td>
<td id="rightlaign">Rate (Incl. Tax)</td>
<td id="rightlaign">per</td>
<td id="rightlaign">GST(%)</td>
<td id="rightlaign">Disc</td>
<td id="rightlaign">Amount</td>
</tr>

<?php
// Diaper invoices only, per explicit request: hovering a line's Amount cell
// shows that line's own SGST/CGST split (half the line's GST, same halving
// the invoice-level SGST/CGST rows below already do) without having to
// cross-reference the HSN-wise table further down the page.
$_isDiaperInvoice = tpResolveProductType($result_Invoice_Details['product_type'] ?? null) === 'diaper';
$invno = 0; foreach ($invoice_items as $item):
    $invno++;
    $qty           = (int)$item['quantity'];
    $gst_pct       = (int)$item['gst_percentage'];
    $gst_type      = $item['gst_type'] ?? 'exclusive';
    $mrp           = (float)$item['mrp'];
    $taxable_value = $item['taxable_value'];
    // Rate column is always the taxable (excl.-of-tax) per-unit price, same
    // convention as the Amount column below — for an 'inclusive' product the
    // stored rate already has GST baked in, so it's carved out here rather
    // than printed as-is (which would silently overstate the taxable rate).
    $rate          = (float)$item['taxable_rate'];
    $rate_incl     = (float)$item['taxable_rate_incl'];
    $item_disc_amt = (float)($item['discount_amount'] ?? 0);
    $item_disc_pct = (float)($item['discount_percentage'] ?? 0);
?>
<tr>
<td><?= $invno; ?></td>
<td><b><?= htmlspecialchars($item['productName']); ?></b></td>
<td id="rightlaign"><?= htmlspecialchars($item['hsn']); ?></td>
<td id="rightlaign"><?= inr_format($qty, 0); ?> Packs</td>
<?php if ($show_carton_cols): ?>
<td id="rightlaign"><?= ($item['packs_per_carton'] !== null && $item['packs_per_carton'] !== '') ? inr_format((int)$item['packs_per_carton'], 0) : '—'; ?></td>
<td id="rightlaign"><?= $item['carton_display']; ?></td>
<?php endif; ?>
<td id="rightlaign"><?= inr_format($mrp, 2); ?></td>
<td id="rightlaign"><?= inr_format($rate, 2); ?></td>
<td id="rightlaign"><?= inr_format($rate_incl, 2); ?></td>
<td id="rightlaign">Packs</td>
<td id="rightlaign"><?= $gst_pct; ?>%</td>
<td id="rightlaign"><?= inr_format($item_disc_amt, 2); ?><br/>(<?= fmt_gst_pct($item_disc_pct); ?>%)</td>
<?php if ($_isDiaperInvoice && $gst_pct > 0):
    $item_half_amt = ($taxable_value * $gst_pct / 100) / 2;
    $item_half_pct = fmt_gst_pct($gst_pct / 2);
    // A custom hover box (#gstTipBox below) instead of the native `title`
    // tooltip — the OS-native tooltip renders with its own system font,
    // which doesn't reliably carry the ₹ glyph (showed as "?"), and gives
    // no control over showing the line Amount alongside SGST/CGST. This
    // box is rendered by the page itself, same font as everything else.
    $item_gst_tip = 'SGST (' . $item_half_pct . '%): ' . $Currency_symbol . ' ' . inr_format($item_half_amt, 2)
        . '<br>CGST (' . $item_half_pct . '%): ' . $Currency_symbol . ' ' . inr_format($item_half_amt, 2)
        . '<br>Amount: ' . $Currency_symbol . ' ' . inr_format($taxable_value, 2);
?>
<td id="rightlaign" class="gst-hover-cell" data-gst-tip="<?= htmlspecialchars($item_gst_tip, ENT_QUOTES); ?>"><?= inr_format($taxable_value, 2); ?></td>
<?php else: ?>
<td id="rightlaign"><?= inr_format($taxable_value, 2); ?></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>

<tr>
<td></td><td></td><td></td>
<td id="rightlaign"><b><?= inr_format($Totalquantity123, 0); ?> Packs</b></td>
<?php if ($show_carton_cols): ?>
<td></td>
<td id="rightlaign"><b><?= inr_format($TotalCartons123, 0); ?> ctn</b></td>
<?php endif; ?>
<td></td><td></td><td></td><td></td><td></td><td></td>
<td id="rightlaign"><b><?= $Currency_symbol; ?>&nbsp;<?= inr_format($TotalAMount123, 2); ?></b></td>
</tr>

<?php if ($discount_amount > 0): ?>
<tr id="bottombordervl">
<td></td><td id="rightlaign"><b><i>Discount</i></b></td>
<td></td><td></td>
<?php if ($show_carton_cols): ?><td></td><td></td><?php endif; ?>
<td></td><td></td><td></td><td></td><td></td><td></td>
<td id="rightlaign"><b>−<?= $Currency_symbol; ?>&nbsp;<?= inr_format($discount_amount, 2); ?></b></td>
</tr>
<?php endif; ?>
<?php if ($totalgstamount > 0):
    $SGST = inr_format($totalgstamount / 2, 2);
    $CGST = inr_format($totalgstamount / 2, 2);
    $__half_pct = fmt_gst_pct($__inv_gst_pct / 2);
?>
<tr id="bottombordervl">
<td></td><td id="rightlaign"><b><i>SGST (<?= $__half_pct; ?>%)</i></b></td>
<td></td><td></td>
<?php if ($show_carton_cols): ?><td></td><td></td><?php endif; ?>
<td></td><td></td><td></td><td></td><td></td><td></td>
<td id="rightlaign"><b><?= $Currency_symbol; ?>&nbsp;<?= $SGST; ?></b></td>
</tr>
<tr id="bottombordervl">
<td></td><td id="rightlaign"><b><i>CGST (<?= $__half_pct; ?>%)</i></b></td>
<td></td><td></td>
<?php if ($show_carton_cols): ?><td></td><td></td><?php endif; ?>
<td></td><td></td><td></td><td></td><td></td><td></td>
<td id="rightlaign"><b><?= $Currency_symbol; ?>&nbsp;<?= $CGST; ?></b></td>
</tr>
<?php endif; ?>

<?php if ($courier_charges > 0): ?>
<tr id="bottombordervl">
<td></td><td id="rightlaign"><b><i>Courier Charges</i></b></td>
<td></td><td></td>
<?php if ($show_carton_cols): ?><td></td><td></td><?php endif; ?>
<td></td><td></td><td></td><td></td><td></td><td></td>
<td id="rightlaign"><b><?= $Currency_symbol; ?>&nbsp;<?= inr_format($courier_charges, 2); ?></b></td>
</tr>
<?php endif; ?>

<tr id="bottombordervl">
<td></td><td id="rightlaign"><b><i>Total</i></b></td>
<td></td><td></td>
<?php if ($show_carton_cols): ?><td></td><td></td><?php endif; ?>
<td></td><td></td><td></td><td></td><td></td><td></td>
<td id="rightlaign"><b><?= $Currency_symbol; ?>&nbsp;<?= inr_format($grand_total, 2); ?></b></td>
</tr>
</table>
<div style="clear:both;"></div>

<table width="100%">
<tr>
<td width="70%">Amount Chargeable (in words)</td>
<td align="right">E. &amp; O.E</td>
</tr>
<tr>
<td><b><?= $Currency_Name; ?> <?= ucwords($result); ?> Only</b></td>
<td></td>
</tr>
</table>

<!---------------------HSN WISE TOTAL------------------------------>
<table width="100%" id="hsnsac">
<tr>
<td align="center">HSN/SAC</td>
<td align="right">Taxable<br/>Value</td>
<td align="right" colspan="2">CGST</td>
<td align="right" colspan="2">SGST</td>
<td align="right">Total<br/>Tax Amount</td>
</tr>
<tr>
<td></td><td></td>
<td align="right">Rate</td><td align="right">Amount</td>
<td align="right">Rate</td><td align="right">Amount</td>
<td></td>
</tr>
<?php foreach ($hsn_totals as $hsncode => $hsnamt):
    $hsn_gst   = $hsn_gst_totals[$hsncode] ?? 0;
    $hsn_half  = $hsn_gst / 2;
    $hsn_rate  = ($hsn_gst_pct[$hsncode] ?? 0) / 2;
?>
<tr>
<td><?= htmlspecialchars($hsncode); ?></td>
<td align="right"><?= inr_format($hsnamt, 2); ?></td>
<td align="right"><?= fmt_gst_pct($hsn_rate); ?>%</td>
<td align="right"><?= inr_format($hsn_half, 2); ?></td>
<td align="right"><?= fmt_gst_pct($hsn_rate); ?>%</td>
<td align="right"><?= inr_format($hsn_half, 2); ?></td>
<td align="right"><?= inr_format($hsn_gst, 2); ?></td>
</tr>
<?php endforeach; ?>
<tr>
<td align="right"><b>Total&nbsp;</b></td>
<td align="right"><b><?= inr_format($TotalAMount123, 2); ?></b></td>
<td></td>
<td align="right"><b><?= inr_format($totalgstamount / 2, 2); ?></b></td>
<td></td>
<td align="right"><b><?= inr_format($totalgstamount / 2, 2); ?></b></td>
<td align="right"><b><?= inr_format($totalgstamount, 2); ?></b></td>
</tr>
</table>
<!---------------------HSN WISE TOTAL----END***------------------------->

<table width="100%">
<tr>
<td width="50%">
<?php if ($totalgstamount > 0): ?>
<div>&nbsp;Tax Amount (in words): <b><?= $Currency_Name; ?> <?= ucwords($TAXresult); ?> Only</b></div>
<?php else: ?>
<div>&nbsp;Tax Amount (in words): <b>Nil</b></div>
<?php endif; ?>

<br/>
<div style="width:99%;margin:0 auto;"><u>Declaration:</u><br/>We declare that this invoice shows the actual price of the goods described and that all particulars are true and correct.</div>
</td>
<td>
<table align="right">
<tr><td>A/c Name</td><td>&nbsp;:&nbsp;<?= htmlspecialchars($result_Godown['acname']); ?></td></tr>
<tr><td>A/c Number</td><td>&nbsp;:&nbsp;<?= htmlspecialchars($result_Godown['acnumber']); ?></td></tr>
<tr><td>Bank Name</td><td>&nbsp;:&nbsp;<?= htmlspecialchars($result_Godown['bankname']); ?></td></tr>
<tr><td>Branch Name</td><td>&nbsp;:&nbsp;<?= htmlspecialchars($result_Godown['branchname']); ?></td></tr>
<tr><td>IFS Code</td><td>&nbsp;:&nbsp;<?= htmlspecialchars($result_Godown['ifsc']); ?></td></tr>
<tr><td>UPI Number</td><td>&nbsp;:&nbsp;<?= htmlspecialchars($result_Godown['upinumber']); ?></td></tr>
</table>
</td>
</tr>
</table>

<table width="100%" id="sealsign">
<tr>
<td width="50%" align="left">Territory Partner's Seal and Signature</td>
<td align="right">for <b><?= htmlspecialchars($result_Godown['gname']); ?></b></td>
</tr>
<tr><td>&nbsp;</td><td>&nbsp;</td></tr>
<tr>
<td></td>
<td align="right">Authorised Signatory</td>
</tr>
</table>
<div style="clear:both;"></div>
</div>
<?php
// A CP-sourced invoice (stock moved from that Channel Partner's own
// location, not a company godown) is subject to THAT CP's own district
// jurisdiction instead of the company's Erode HQ — cp_district only ever
// resolves (via source_cp_id or the legacy source_location_id join, see
// TpInvoiceData.php) when the invoice is genuinely CP-sourced, so it
// doubles as the "is this CP-sourced" signal. 2026-12-02, user request.
$__jurisdiction = !empty($result_Invoice_Details['cp_district']) ? strtoupper($result_Invoice_Details['cp_district']) : 'ERODE';
?>
<div align="center">SUBJECT TO <?= htmlspecialchars($__jurisdiction); ?> JURISDICTION</div>
<div align="center">This is a Computer Generated Invoice</div>
<?php if (!$forPdf): ?>
<div id="gstTipBox"></div>
<script>
(function(){
    var box = document.getElementById('gstTipBox');
    if (!box) return;
    document.querySelectorAll('.gst-hover-cell').forEach(function(el){
        el.addEventListener('mouseenter', function(){
            box.innerHTML = el.getAttribute('data-gst-tip');
            box.style.display = 'block';
        });
        el.addEventListener('mousemove', function(e){
            box.style.left = (e.clientX + 14) + 'px';
            box.style.top = (e.clientY + 14) + 'px';
        });
        el.addEventListener('mouseleave', function(){
            box.style.display = 'none';
        });
    });
})();
</script>
<?php endif; ?>
<?php
    return ob_get_clean();
}

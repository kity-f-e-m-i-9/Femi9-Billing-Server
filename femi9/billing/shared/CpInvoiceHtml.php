<?php
/**
 * Renders one CP invoice-cum-delivery-note as an HTML fragment. This single
 * document serves as both the tax invoice and the delivery note (spec:
 * "the invoice IS the delivery note — one document, one auto-generated
 * number"), so it carries pricing plus a goods-receipt signature block,
 * rather than being split into two separate printouts.
 *
 * Styled to match the formal tax-invoice layout shared/TpInvoiceHtml.php
 * uses (bordered seller/buyer boxes, Sl No./Description/HSN/Qty/Rate/Amount
 * item table, jurisdiction footer) per 2026-12-02 user request — but this
 * is still NOT a GST tax invoice (no GST is computed or charged on a CP
 * invoice), so there is deliberately no GST%/CGST/SGST column or HSN-wise
 * tax-total table the way the TP invoice has; only the HSN/SAC reference
 * code itself (from products.hsn) is shown, same column position.
 */

function render_cp_invoice_html(array $invData): string {
    $inv = $invData['result_Invoice_Details'];
    $items = $invData['result_Items'];
    $business_name = $invData['business_name'];
    $box_totals = $invData['cp_box_totals'] ?? null;

    $delivery_line1 = $inv['use_default_delivery_address'] ? $inv['branch_line1'] : ($inv['custom_delivery_line1'] ?? '');
    $delivery_line2 = $inv['use_default_delivery_address'] ? $inv['branch_line2'] : ($inv['custom_delivery_line2'] ?? '');
    $delivery_city  = $inv['use_default_delivery_address'] ? $inv['branch_city']  : ($inv['custom_delivery_city'] ?? '');
    $delivery_state = $inv['use_default_delivery_address'] ? $inv['branch_state'] : ($inv['custom_delivery_state'] ?? '');
    $delivery_pin   = $inv['use_default_delivery_address'] ? $inv['branch_pincode'] : ($inv['custom_delivery_pincode'] ?? '');

    $totalQty = 0;
    foreach ($items as $item) { $totalQty += (int)$item['quantity']; }

    ob_start();
    ?>
    <style type="text/css">
    .maincontainar{width:100%;height:auto;border:1px solid #000;box-sizing:border-box;font-family:arial,"DejaVu Sans";}
    .maincontainar hr{border-bottom:1px solid #000;margin:6px 0;}
    #toptl{width:100%;padding:5px;font-weight:bold;border-bottom:1px solid #000;text-align:center;font-size:20px;}
    #toptl .subheading{display:block;font-size:13px;font-weight:normal;letter-spacing:1px;margin-top:2px;}
    .second_containar{width:100%;border-collapse:collapse;}
    .second_containar td:nth-child(1){border-right:1px solid #000;padding:0;}
    #noneborder td{border:0 !important;font-size:14px;line-height:20px;}
    #second_topvl{width:100%;padding:5px;border-bottom:1px solid #000;border-collapse:collapse;}
    #second_topvl td{padding:5px;}
    #border_nbottom td{border-bottom:1px solid #000;}
    .cusdetaiis{margin-left:10px;font-size:14px;line-height:20px;}
    #cmpname{font-size:17px;font-weight:bold;}
    .item_list{width:100%;border-top:1px solid #000;border-collapse:collapse;}
    .item_list td{border-right:1px solid #000;padding:5px;font-size:14px;vertical-align:top;}
    .item_list td:last-child{border-right:0;padding-right:8px;}
    #bordervl td{border-bottom:1px solid #000;padding:5px;}
    #rightlaign{text-align:right;}
    #bottombordervl{border-top:1px solid #000;border-bottom:1px solid #000;}
    #sealsign{border-collapse:collapse;width:100%;}
    #sealsign td{padding:3px;}
    #sealsign tr:nth-child(1){border-top:1px solid #000;}
    #sealsign tr td:nth-child(1){border-right:1px solid #000;}
    @media print {
        @page { margin: 6mm; }
        body * { visibility: hidden; }
        #divToPrint, #divToPrint * { visibility: visible; }
        #divToPrint { position: absolute; left: 0; top: 0; width: 100%; }
        #divToPrintScroll { overflow: visible !important; }
        .maincontainar { width: 100% !important; min-width: 0 !important; }
    }
    </style>

    <div class="maincontainar">
    <table id="toptl">
    <tr><td><?= htmlspecialchars($business_name) ?><span class="subheading">INVOICE CUM DELIVERY NOTE</span></td></tr>
    </table>

    <table class="second_containar">
    <tr valign="top">
    <td width="50%">
        <table id="noneborder">
        <tr valign="top">
        <td valign="top">
            <span id="cmpname"><?= htmlspecialchars($inv['godown_name'] ?? '-') ?></span><br/>
            <?php if (!empty($inv['godown_address_line1'])): ?><?= htmlspecialchars($inv['godown_address_line1']) ?><br/><?php endif; ?>
            <?php if (!empty($inv['godown_address_line2'])): ?><?= htmlspecialchars($inv['godown_address_line2']) ?><br/><?php endif; ?>
            <?php if (!empty($inv['godown_gstin'])): ?><b>GSTIN/UIN :</b> <?= htmlspecialchars($inv['godown_gstin']) ?><br/><?php endif; ?>
            <?php if (!empty($inv['godown_state'])): ?><b>State Name</b> : <?= htmlspecialchars($inv['godown_state']) ?><?php if (!empty($inv['godown_state_code'])): ?> <b>Code</b> : <?= htmlspecialchars($inv['godown_state_code']) ?><?php endif; ?><br/><?php endif; ?>
            <?php if (!empty($inv['godown_contact'])): ?><b>Contact</b> : <?= htmlspecialchars($inv['godown_contact']) ?><br/><?php endif; ?>
            <?php if (!empty($inv['godown_email'])): ?><b>Email</b> : <?= htmlspecialchars($inv['godown_email']) ?><?php endif; ?>
        </td>
        </tr>
        </table>
        <hr/>
        <p class="cusdetaiis">
        Consignee / Buyer (Bill to / Deliver to):<br/>
        <b><?= htmlspecialchars($inv['cp_name']) ?></b> (<?= htmlspecialchars($inv['cp_code']) ?>)<br/>
        <?php if (!empty($inv['cp_gstin'])): ?>GSTIN: <?= htmlspecialchars($inv['cp_gstin']) ?><br/><?php endif; ?>
        Mobile:&nbsp;<?= htmlspecialchars($inv['cp_mobile']) ?><br/>
        <?= implode('<br/>', array_map('htmlspecialchars', array_filter([
            $delivery_line1, $delivery_line2,
            implode(', ', array_filter([$delivery_city, $delivery_state])),
            !empty($delivery_pin) ? 'Pincode: ' . $delivery_pin : '',
        ]))) ?>
        </p>
    </td>
    <td valign="top">
        <table id="second_topvl">
        <tr id="border_nbottom">
        <td>Invoice / Delivery Note No<br/><b><?= htmlspecialchars($inv['invoice_number']) ?></b></td>
        <td>Invoice Date<br/><b><?= htmlspecialchars(date('d M Y', strtotime($inv['invoice_date']) ?: 0)) ?></b></td>
        </tr>
        <tr id="border_nbottom" valign="top">
        <td height="50">Dispatched From<br/><b><?= htmlspecialchars($inv['godown_name'] ?? '-') ?></b></td>
        <td>Dispatched through<br/>&nbsp;</td>
        </tr>
        <tr valign="top">
        <td height="50" colspan="2">Terms of Delivery<br/>&nbsp;</td>
        </tr>
        </table>
    </td>
    </tr>
    </table>

    <table class="item_list">
    <tr id="bordervl">
    <td>Sl No.</td>
    <td>Description of Goods</td>
    <td id="rightlaign">HSN/SAC</td>
    <td id="rightlaign">Qty</td>
    <td id="rightlaign">Rate</td>
    <td id="rightlaign">Boxes</td>
    <td id="rightlaign">Amount</td>
    </tr>
    <?php foreach ($items as $i => $item): ?>
    <tr>
    <td><?= $i + 1 ?></td>
    <td><b><?= htmlspecialchars($item['productName']) ?></b></td>
    <td id="rightlaign"><?= htmlspecialchars($item['hsn'] ?? '') ?></td>
    <td id="rightlaign"><?= (int)$item['quantity'] ?></td>
    <td id="rightlaign"><?= number_format((float)$item['rate'], 2) ?></td>
    <td id="rightlaign"><?= htmlspecialchars((string)($item['box_display'] ?? '')) ?></td>
    <td id="rightlaign"><?= number_format((float)$item['amount'], 2) ?></td>
    </tr>
    <?php endforeach; ?>
    <tr id="bottombordervl">
    <td></td><td></td><td></td>
    <td id="rightlaign"><b><?= $totalQty ?></b></td>
    <td></td>
    <td id="rightlaign"><b><?= $box_totals ? htmlspecialchars($box_totals['TotalBoxesDisplay']) : '' ?></b></td>
    <td id="rightlaign"><b><?= number_format((float)$inv['total_amount'], 2) ?></b></td>
    </tr>
    </table>
    <div style="clear:both;"></div>

    <table width="100%" style="margin-top:30px;">
    <tr>
    <td style="width:50%;">Received the above goods in good condition.</td>
    <td style="width:50%;text-align:right;">For <?= htmlspecialchars($business_name) ?></td>
    </tr>
    </table>
    <table width="100%" id="sealsign">
    <tr><td>&nbsp;</td><td>&nbsp;</td></tr>
    <tr>
    <td width="50%" align="left">Receiver's Signature: ___________________</td>
    <td align="right">Authorised Signatory</td>
    </tr>
    </table>
    <div style="clear:both;"></div>
    </div>
    <div align="center">SUBJECT TO ERODE JURISDICTION</div>
    <div align="center">This is a Computer Generated Invoice</div>
    <?php
    return ob_get_clean();
}

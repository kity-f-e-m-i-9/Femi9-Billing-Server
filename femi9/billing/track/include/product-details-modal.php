<!-- Shared "Product Details" modal — shows an invoice's items in the same
     SI No / Description / HSN / Quantity / Rate / Packs-per-Carton / Cartons / Box
     table format as company/dispatch-slip-print.php, so Track staff see the
     identical box/carton breakdown the dispatch slip itself will print. -->
<div class="modal fade" id="productDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Product Details — Invoice <span id="pdModalInvoiceNumber"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm" style="font-size:12.5px;min-width:620px;">
                        <thead style="background:#f8fafc;">
                            <tr>
                                <th style="white-space:nowrap;">SI No</th>
                                <th style="min-width:180px;">Description of Goods</th>
                                <th style="white-space:nowrap;">HSN/SAC</th>
                                <th style="white-space:nowrap;">Quantity</th>
                                <th style="white-space:nowrap;">Rate</th>
                                <th style="white-space:nowrap;">Packs/Carton</th>
                                <th style="white-space:nowrap;">Cartons</th>
                                <th style="white-space:nowrap;">Box</th>
                            </tr>
                        </thead>
                        <tbody id="pdModalBody"></tbody>
                        <tfoot>
                            <tr style="font-weight:700;background:#f8fafc;">
                                <td colspan="3">Total</td>
                                <td id="pdModalTotalQty"></td>
                                <td></td>
                                <td></td>
                                <td id="pdModalTotalCartons"></td>
                                <td id="pdModalTotalBoxes"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<script>
function openProductDetailsModal(invoiceNumber, summary) {
    $('#pdModalInvoiceNumber').text(invoiceNumber);
    var body = $('#pdModalBody').empty();
    var totalQty = 0, totalCartons = 0;
    if (summary && summary.lines && summary.lines.length) {
        summary.lines.forEach(function (line, idx) {
            totalQty += line.qty || 0;
            totalCartons += line.cartons || 0;
            var row = $('<tr>');
            row.append($('<td>').text(idx + 1));
            row.append($('<td>').text(line.name || ''));
            row.append($('<td>').text(line.hsn || '-'));
            row.append($('<td>').text(line.qty));
            row.append($('<td>').text(line.rate ? Number(line.rate).toFixed(2) : '-'));
            row.append($('<td>').text(line.packs_per_carton || '-'));
            row.append($('<td>').text(line.packs_per_carton ? line.cartons : '-'));
            row.append($('<td>').text(line.box_text || '-'));
            body.append(row);
        });
    } else {
        body.append('<tr><td colspan="8" class="text-muted text-center">No product details found for this invoice.</td></tr>');
    }
    $('#pdModalTotalQty').text(totalQty);
    $('#pdModalTotalCartons').text(totalCartons || '-');
    $('#pdModalTotalBoxes').text(summary && summary.total_boxes_display ? summary.total_boxes_display : '-');
    $('#productDetailsModal').modal('show');
}
</script>

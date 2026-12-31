<!-- Shared "Update Tracking" modal — used by both invoice-tracking.php (new
     entry) and updated-tracking.php (edit). The calling page's own JS fills
     the fields in and wires the Save button; this partial only renders the
     markup. -->
<div class="modal fade" id="trackingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Update Tracking — Invoice <span id="trkModalInvoiceNumber"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="trkModalInvoiceId">
                <input type="hidden" id="trkModalEntityType" value="tp">
                <input type="hidden" id="trkModalCarrierCode">
                <div class="mb-3">
                    <label class="form-label">Tag (sent to 17Track)</label>
                    <input type="text" id="trkModalTag" class="form-control" readonly style="background:#f1f5f9;">
                    <div class="form-text">Your TP's invoice number — filled in automatically, sent to 17Track so this number shows up tagged the same way in their own dashboard.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Carrier (17Track)</label>
                    <select id="trkModalCarrierSelect" class="form-control" style="width:100%;" data-placeholder="Search and pick the exact carrier…"></select>
                    <div class="form-text">Pick the exact carrier like you would in 17Track's own "Add number" screen — this replaces guessing the carrier from the Courier Name text below.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Courier Name</label>
                    <input type="text" id="trkModalCourier" class="form-control" placeholder="e.g. VRL, Professional Couriers">
                </div>
                <div class="mb-3">
                    <label class="form-label">Tracking / AWB Number</label>
                    <div class="d-flex gap-2">
                        <input type="text" id="trkModalTrackingNo" class="form-control" placeholder="Tracking / AWB number">
                        <button type="button" class="btn btn-outline-primary text-nowrap" id="trk17CheckBtn" onclick="checkTrack17Status()">Check Status</button>
                    </div>
                    <div id="trk17Result" style="display:none;margin-top:8px;background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;padding:10px 12px;font-size:12.5px;"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Postal Code / Extra Param <span class="text-muted" style="font-weight:normal;">(only if Check Status asks for it)</span></label>
                    <input type="text" id="trkModalCarrierParam" class="form-control" placeholder="e.g. 625017">
                    <div class="form-text">Some carriers reject registration without this — usually the delivery pincode. Pre-filled from this TP's own pincode; change it only if "Check Status" shows an error naming a different required value.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Expected Delivery Date</label>
                    <input type="date" id="trkModalDeliveryDate" class="form-control">
                </div>
                <div class="mb-3">
                    <label class="form-label">Remarks</label>
                    <textarea id="trkModalRemarks" class="form-control" rows="2" placeholder="Any notes"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="saveTrackingModal()">Save</button>
            </div>
        </div>
    </div>
</div>
<script>
function trk17Esc(s) {
    return $('<div>').text(s == null ? '' : String(s)).html();
}

// 17Track's event timestamps already carry a +05:30 offset (IST) — read the
// literal date/time digits out of the string instead of handing it to
// `new Date()`, which would re-interpret it in the browser's own timezone.
function trk17FmtTime(iso) {
    if (!iso) return '';
    var m = String(iso).match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
    if (!m) return iso;
    var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var day = m[3], mon = months[parseInt(m[2], 10) - 1], year = m[1];
    var hour = parseInt(m[4], 10), min = m[5];
    var ampm = hour >= 12 ? 'PM' : 'AM';
    var hour12 = hour % 12 || 12;
    return day + '-' + mon + '-' + year + ', ' + hour12 + ':' + min + ' ' + ampm + ' IST';
}

// jQuery/select2 load AFTER this partial is included (their <script src>
// tags are further down the including page), so this can't init itself at
// parse time — it lazy-inits itself the first time the modal is opened.
var trkCarrierSelectReady = false;
function trkInitCarrierSelect() {
    if (trkCarrierSelectReady) return;
    trkCarrierSelectReady = true;
    $('#trkModalCarrierSelect').select2({
        dropdownParent: $('#trackingModal'),
        placeholder: 'Search and pick the exact carrier…',
        allowClear: true,
        minimumInputLength: 0,
        ajax: {
            url: 'track17-carriers-ajax.php',
            dataType: 'json',
            delay: 250,
            data: function (params) { return { q: params.term || '' }; },
            processResults: function (data) { return { results: data.results }; }
        }
    }).on('select2:select', function (e) {
        $('#trkModalCarrierCode').val(e.params.data.id);
        // Auto-fill Courier Name for display, stripping the "(Country)" suffix.
        $('#trkModalCourier').val(String(e.params.data.text || '').replace(/\s*\([^)]*\)\s*$/, ''));
    }).on('select2:clear', function () {
        $('#trkModalCarrierCode').val('');
    });
}

// Pre-selects the Carrier dropdown with a saved {id, name} pair (edit mode) —
// select2's remote data source has no option element for it yet, so one is
// created and pre-selected manually before triggering the change.
function trkSetCarrierSelect(carrierCode, carrierDisplayName) {
    trkInitCarrierSelect();
    var $sel = $('#trkModalCarrierSelect');
    $sel.empty();
    if (carrierCode) {
        var opt = new Option(carrierDisplayName || ('Carrier #' + carrierCode), carrierCode, true, true);
        $sel.append(opt).trigger('change');
    } else {
        $sel.trigger('change');
    }
    $('#trkModalCarrierCode').val(carrierCode || '');
}

function checkTrack17Status() {
    var num = $('#trkModalTrackingNo').val().trim();
    var $out = $('#trk17Result');
    if (!num) { alert('Enter a tracking number first.'); return; }
    var $btn = $('#trk17CheckBtn');
    $btn.prop('disabled', true).text('Checking…');
    $out.show().html('<span class="text-muted">Checking with courier…</span>');
    var entityType = $('#trkModalEntityType').val() || 'tp';
    var trk17Payload = {
        tracking_number: num,
        courier_name: $('#trkModalCourier').val().trim(),
        carrier_code: $('#trkModalCarrierCode').val(),
        tag: $('#trkModalTag').val(),
        carrier_param: $('#trkModalCarrierParam').val().trim(),
        entity_type: entityType
    };
    if (entityType === 'cp') { trk17Payload.cp_invoice_id = $('#trkModalInvoiceId').val(); }
    else { trk17Payload.tp_invoice_id = $('#trkModalInvoiceId').val(); }
    $.post('track17-check-ajax.php', trk17Payload)
        .done(function (res) {
            if (!res.success) {
                $out.html('<span class="text-danger">' + trk17Esc(res.message || 'Could not check this number.') + '</span>');
                return;
            }
            var html = '<b>Status:</b> ' + trk17Esc(res.status_label);
            if (res.carrier_name) { html += ' &nbsp;·&nbsp; <b>Courier:</b> ' + trk17Esc(res.carrier_name); }
            if (res.latest_event) {
                html += '<br><b>Latest:</b> ' + trk17Esc(res.latest_event.description);
                if (res.latest_event.location) { html += ' — ' + trk17Esc(res.latest_event.location); }
                if (res.latest_event.time) { html += ' (' + trk17Esc(trk17FmtTime(res.latest_event.time)) + ')'; }
            }
            if (res.events && res.events.length > 1) {
                html += '<br><details style="margin-top:6px;"><summary style="cursor:pointer;color:#667eea;">View full history (' + res.events.length + ' events)</summary><div style="margin-top:6px;">';
                res.events.forEach(function (ev) {
                    html += '<div style="padding:3px 0;border-top:1px solid #e5e7eb;">' + trk17Esc(trk17FmtTime(ev.time)) + ' — ' + trk17Esc(ev.description) + (ev.location ? ' (' + trk17Esc(ev.location) + ')' : '') + '</div>';
                });
                html += '</div></details>';
            }
            $out.html(html);
        })
        .fail(function () { $out.html('<span class="text-danger">Could not reach the server.</span>'); })
        .always(function () { $btn.prop('disabled', false).text('Check Status'); });
}
</script>

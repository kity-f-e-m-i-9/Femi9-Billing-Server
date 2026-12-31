<?php include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('territory_partner_edit');
require_once("include/PartnerZones.php");
error_reporting(0);
include("config.php");
ensurePartnerZonesTables($db_conn);

$zones = getAllZonesWithCounts($db_conn);

// Editing an existing zone — pre-fill the picker with its current districts.
$editZoneId = (int)($_GET['edit'] ?? 0);
$editZoneName = '';
if ($editZoneId > 0) {
    $stmt = $db_conn->prepare("SELECT name FROM partner_zones WHERE id = ?");
    $stmt->bind_param('i', $editZoneId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row) { $editZoneName = $row['name']; } else { $editZoneId = 0; }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage Zones : <?php echo $business_name; ?></title>
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/plugins/select2/css/select2.min.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/images/neptune.png" />
    <style>
        .zone-card { background:#fff; border-radius:10px; padding:16px 18px; margin-bottom:12px; box-shadow:0 1px 4px rgba(0,0,0,0.06); border-left:4px solid #667eea; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .zone-card h5 { margin:0 0 4px 0; font-weight:700; }
        .zone-card .meta { color:#6b7280; font-size:12.5px; }
        .zone-badge { font-size:10.5px; background:#fbe6e6; color:#d03b3b; border-radius:8px; padding:1px 6px; margin-left:6px; }
        .select2-result-district.assigned { color:#9ca3af; }
        .select2-container .select2-selection--multiple { min-height:38px; }
    </style>
</head>
<body>
    <div class="app align-content-stretch d-flex flex-wrap">
        <div class="app-sidebar">
            <?php include("logo.php"); ?>
            <?php include("femi_menu.php"); ?>
        </div>
        <div class="app-container">
            <?php include("app-header.php"); ?>
            <div class="app-content">
                <div class="content-wrapper">
                    <div class="container-fluid">

                        <div class="page-description">
                            <h1>Manage Zones</h1>
                        </div>

                        <?php if (isset($_SESSION['successMessage'])): ?>
                        <div class="alert alert-success"><?=htmlspecialchars($_SESSION['successMessage']); unset($_SESSION['successMessage']);?></div>
                        <?php endif; ?>
                        <?php if (isset($_SESSION['errorMessage'])): ?>
                        <div class="alert alert-danger"><?=htmlspecialchars($_SESSION['errorMessage']); unset($_SESSION['errorMessage']);?></div>
                        <?php endif; ?>

                        <div class="row">
                            <div class="col-md-5">
                                <div class="card">
                                    <div class="card-body">
                                        <h5 class="mb-3">Existing Zones</h5>
                                        <?php if (empty($zones)): ?>
                                        <p class="text-muted">No zones yet — create one on the right.</p>
                                        <?php else: foreach ($zones as $z): ?>
                                        <div class="zone-card">
                                            <div>
                                                <h5><?=htmlspecialchars($z['name'])?></h5>
                                                <div class="meta"><?=(int)$z['district_count']?> district(s) &middot; <?=(int)$z['tp_count']?> TP(s)</div>
                                            </div>
                                            <div class="d-flex gap-2">
                                                <a href="manage-zones.php?edit=<?=(int)$z['id']?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                                <form method="post" action="manage-zones-action.php" onsubmit="return confirm('Delete this zone? TPs in it are not affected, only the zone grouping.');" style="display:inline;">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="zone_id" value="<?=(int)$z['id']?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                                </form>
                                            </div>
                                        </div>
                                        <?php endforeach; endif; ?>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-7">
                                <div class="card">
                                    <div class="card-body">
                                        <h5 class="mb-3"><?=$editZoneId > 0 ? 'Edit Zone' : 'Add Zone'?></h5>
                                        <form method="post" action="manage-zones-action.php" id="zoneForm">
                                            <input type="hidden" name="action" value="save">
                                            <input type="hidden" name="zone_id" value="<?=(int)$editZoneId?>">
                                            <div class="mb-3">
                                                <label class="form-label">Zone Name</label>
                                                <input type="text" name="name" class="form-control" required value="<?=htmlspecialchars($editZoneName)?>">
                                            </div>

                                            <div class="row">
                                                <div class="col-md-4">
                                                    <label class="form-label">Country</label>
                                                    <select id="countrySelect" class="form-control">
                                                        <option value="">-- Select Country --</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-4">
                                                    <label class="form-label">State</label>
                                                    <select id="stateSelect" class="form-control" multiple="multiple" style="width:100%;" disabled></select>
                                                </div>
                                                <div class="col-md-4">
                                                    <label class="form-label">District</label>
                                                    <select id="districtSelect" class="form-control" multiple="multiple" style="width:100%;" disabled></select>
                                                </div>
                                            </div>
                                            <p class="text-muted small mt-2">Select a Country, then type/pick one or more States, then type/pick the Districts for this zone — earlier picks stay selected even if you change the State selection afterward. A district already used by another zone shows its zone name and can't be picked.</p>

                                            <div id="selectedDistrictsBox"></div>

                                            <button type="submit" class="btn btn-primary mt-2"><i class="material-icons" style="font-size:16px;vertical-align:middle;">save</i> Save Zone</button>
                                            <?php if ($editZoneId > 0): ?>
                                            <a href="manage-zones.php" class="btn btn-secondary mt-2">Cancel Edit</a>
                                            <?php endif; ?>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
    <script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
    <script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="../../assets/plugins/pace/pace.min.js"></script>
    <script src="../../assets/plugins/select2/js/select2.full.min.js"></script>
    <script src="../../assets/js/main.min.js"></script>
    <script src="../../assets/js/custom.js"></script>
    <script>
    var EDIT_ZONE_ID = <?=json_encode($editZoneId)?>;
    // Districts already picked for this zone (when editing) — pre-selected
    // once they appear in the cascading list below.
    var preCheckedDistricts = <?=json_encode(array_map('intval', $editZoneId > 0 ? getZoneDistrictNodeIds($db_conn, $editZoneId) : []))?>;
    // id -> name, tracked across state/district reloads so switching states
    // doesn't lose earlier picks (select2 needs the <option> to exist to
    // keep it selected, so a district from an earlier state must stay in
    // the DOM even after a different state is picked). Seeded with the
    // zone's existing districts (by id+name) so Save works even if the
    // picker is never re-navigated back to those states/districts.
    var checkedDistricts = <?php
        $seed = [];
        if ($editZoneId > 0) {
            foreach (getZoneDistrictNodeIds($db_conn, $editZoneId) as $did) { $seed[$did] = null; }
            if (!empty($seed)) {
                $ids = array_keys($seed);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $typesX = str_repeat('i', count($ids));
                $stmtX = $db_conn->prepare("SELECT id, name FROM partner_location_nodes WHERE id IN ($placeholders)");
                $stmtX->bind_param($typesX, ...$ids);
                $stmtX->execute();
                foreach ($stmtX->get_result()->fetch_all(MYSQLI_ASSOC) as $rowX) { $seed[(int)$rowX['id']] = $rowX['name']; }
                $stmtX->close();
            }
        }
        echo json_encode($seed, JSON_FORCE_OBJECT);
    ?>;

    // Renders one <option> for the District select2 — a plain name, plus a
    // data-zone attribute (read by formatDistrictOption below) when this
    // district is already claimed by another zone, so it shows that zone's
    // name as a badge in the dropdown and can't be picked.
    function districtOptionHtml(id, name, assignedZoneName, selected) {
        var $opt = $('<option></option>').attr('value', id).text(name);
        if (selected) $opt.prop('selected', true);
        if (assignedZoneName) {
            $opt.prop('disabled', true).attr('data-zone', assignedZoneName);
        }
        return $opt;
    }

    function formatDistrictOption(opt) {
        if (!opt.id) return opt.text;
        var zone = $(opt.element).attr('data-zone');
        var $wrap = $('<span></span>').text(opt.text);
        if (zone) {
            $wrap.addClass('select2-result-district assigned');
            $wrap.append($('<span class="zone-badge"></span>').text(zone));
        }
        return $wrap;
    }

    function loadChildren(parentIds, mode) {
        $.getJSON('get-zone-location-children.php', { parent_ids: parentIds.join(','), exclude_zone_id: EDIT_ZONE_ID }, function (rows) {
            if (mode === 'district') {
                var $sel = $('#districtSelect').empty();
                rows.forEach(function (r) {
                    var isAssigned = !!r.assigned_zone_name;
                    var isSelected = !!checkedDistricts[r.id] || preCheckedDistricts.indexOf(r.id) !== -1;
                    $sel.append(districtOptionHtml(r.id, r.name, r.assigned_zone_name, isSelected));
                });
                // Keep previously picked districts from OTHER states in the
                // list too (select2 would otherwise lose a selection whose
                // <option> is removed), shown plainly — they were already
                // eligible when first picked, no need to re-check assignment.
                Object.keys(checkedDistricts).forEach(function (id) {
                    id = parseInt(id, 10);
                    if ($sel.find('option[value="' + id + '"]').length === 0) {
                        $sel.append(districtOptionHtml(id, checkedDistricts[id], null, true));
                    }
                });
                $sel.prop('disabled', rows.length === 0 && Object.keys(checkedDistricts).length === 0).trigger('change');
            } else if (mode === 'state') {
                var $stateSel = $('#stateSelect').empty();
                rows.forEach(function (r) {
                    $stateSel.append($('<option></option>').attr('value', r.id).text(r.name));
                });
                $stateSel.prop('disabled', rows.length === 0).trigger('change');
            } else {
                var $countrySel = $('#countrySelect').empty().append('<option value="">-- Select Country --</option>');
                rows.forEach(function (r) {
                    $countrySel.append($('<option></option>').attr('value', r.id).text(r.name));
                });
            }
        });
    }

    function renderSelectedSummary() {
        var ids = Object.keys(checkedDistricts);
        var html = '<input type="hidden" name="district_ids[]" value="">'; // keeps the key present even if empty
        var names = [];
        ids.forEach(function (id) {
            html += '<input type="hidden" name="district_ids[]" value="' + id + '">';
            names.push(checkedDistricts[id]);
        });
        $('#selectedDistrictsBox').html(html +
            (names.length ? '<p class="small mt-2"><strong>Selected districts:</strong> ' + names.map(function(n){return $('<div>').text(n).html();}).join(', ') + '</p>' : ''));
    }

    $(document).ready(function () {
        $('#stateSelect').select2({ placeholder: 'Type to search State...', allowClear: true, width: '100%' });
        $('#districtSelect').select2({
            placeholder: 'Type to search District...',
            allowClear: true,
            width: '100%',
            templateResult: formatDistrictOption
        });

        $('#countrySelect').on('change', function () {
            var id = parseInt($(this).val(), 10);
            $('#stateSelect').empty().prop('disabled', true).trigger('change');
            $('#districtSelect').empty().prop('disabled', true).trigger('change');
            if (id) loadChildren([id], 'state');
        });

        $('#stateSelect').on('change', function () {
            var ids = ($(this).val() || []).map(function (v) { return parseInt(v, 10); });
            if (ids.length) {
                loadChildren(ids, 'district');
            } else {
                $('#districtSelect').empty().prop('disabled', true).trigger('change');
            }
        });

        $('#districtSelect').on('change', function () {
            var selectedIds = ($(this).val() || []).map(function (v) { return parseInt(v, 10); });
            // Only districts belonging to THIS select's current option list
            // can toggle here; anything from an earlier state stays in
            // checkedDistricts unless explicitly deselected below.
            $(this).find('option').each(function () {
                var id = parseInt($(this).val(), 10);
                if (selectedIds.indexOf(id) !== -1) {
                    checkedDistricts[id] = $(this).text();
                } else {
                    delete checkedDistricts[id];
                }
            });
            renderSelectedSummary();
        });

        loadChildren([], 'country');
        renderSelectedSummary();
    });
    </script>
</body>
</html>

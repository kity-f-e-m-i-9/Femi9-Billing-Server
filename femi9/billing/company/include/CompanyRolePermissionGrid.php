<?php
require_once __DIR__ . '/../../shared/CompanyRoleTemplates.php';

/**
 * Shared permission-grid renderer for Company Roles — one accordion group
 * per real Company sidebar item (same order/labels as femi_menu.php), each
 * showing the real submenu pages that section covers plus the actual real
 * togglable switches (View/Edit/Delete/Login As/Active-Inactive/All) that
 * admin_log actually supports for it. Used by manage-company-roles.php's
 * own Edit Role screen, the "+ Create New Role" modal, AND (with a
 * non-empty $idSuffix) the "Permissions for this new user" inline grid on
 * users_add.php — the last two both live on the same page, so $idSuffix
 * keeps every id/class/data-group this grid generates unique per instance
 * (default '' reproduces the exact ids the first two callers already rely
 * on — e.g. table id stays plain "permGrid" — so neither is touched by
 * this).
 */
function renderCompanyRolePermGrid(array $editPermMap, bool $canEdit, array $pageVisMap = [], string $idSuffix = ''): void
{
    $groupIdx = 0;
    ?>
    <table class="crl-perm-table" id="permGrid<?=htmlspecialchars($idSuffix)?>">
        <thead><tr><th>Sidebar Section / Page</th><th>View</th><th>Add</th><th>Edit</th><th>Delete</th><th>Login As</th><th>Active/Inactive</th><th>All</th></tr></thead>
        <tbody>
        <?php foreach (companyRolePermissionGroups() as $group => $rows): $groupIdx++; $gid = $groupIdx . $idSuffix;
            $groupHasAny = false;
            foreach ($rows as $r) {
                foreach (companyRoleColsForRow($r) as $c) { if (!empty($editPermMap[$c])) { $groupHasAny = true; break 2; } }
            }
            $groupPages = [];
            foreach ($rows as $r) {
                foreach ($r['submenu'] ?? [] as $label) {
                    $groupPages[] = ['slug' => companyRoleSlugify($r['key'], $label), 'label' => $label];
                }
            }
        ?>
            <tr class="crl-group-row" onclick="crlToggleGroup('<?=$gid?>')">
                <td colspan="8">
                    <span class="crl-chevron" id="crl-chev-<?=$gid?>" data-state="<?=$groupHasAny?'open':'closed'?>"><?=$groupHasAny?'&#9660;':'&#9654;'?></span>
                    <?=htmlspecialchars($group)?>
                    <span class="crl-group-status <?=$groupHasAny?'customized':'default'?>"><?=$groupHasAny?'Some access granted':'Nothing granted yet'?></span>
                </td>
            </tr>
            <?php if ($groupPages): ?>
            <tr class="crl-grp-<?=$gid?>" style="<?=$groupHasAny?'':'display:none;'?>">
                <td colspan="8" style="text-align:left;background:#fcfbf7;padding:8px 10px 10px 26px;border-bottom:1px solid #f0f0f0;">
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
                        <span style="color:#888;font-size:11px;">Choose exactly which real pages under this section show in the sidebar (removed = hidden, even though the section itself is granted):</span>
                        <span style="white-space:nowrap;">
                            <a href="javascript:void(0)" onclick="crlToggleGroupPages('<?=$gid?>', true)" style="font-size:11px;margin-left:10px;">Select All</a>
                            <a href="javascript:void(0)" onclick="crlToggleGroupPages('<?=$gid?>', false)" style="font-size:11px;margin-left:10px;">Clear All</a>
                        </span>
                    </div>
                    <div class="lp-wrapper crl-page-picker" id="crlPagePicker<?=$gid?>" data-group="<?=$gid?>" style="max-width:640px;">
                        <div class="lp-control" id="crlPagePickerControl<?=$gid?>" onclick="crlTogglePagePicker('<?=$gid?>', event)">
                            <div class="lp-value" id="crlPagePickerValue<?=$gid?>"></div>
                            <div class="lp-arrow"><i class="material-icons" style="font-size:18px;color:#999;">arrow_drop_down</i></div>
                        </div>
                        <div class="lp-panel" id="crlPagePickerPanel<?=$gid?>" style="display:none;">
                            <div class="lp-search-box"><input type="text" placeholder="Search pages&hellip;" oninput="crlRenderPagePicker('<?=$gid?>', this.value)" onclick="event.stopPropagation()"></div>
                            <div class="lp-body" id="crlPagePickerBody<?=$gid?>"></div>
                        </div>
                    </div>
                    <div style="display:none;">
                    <?php foreach ($groupPages as $p): $pSlug = $p['slug']; $pVisible = !isset($pageVisMap[$pSlug]) || (int) $pageVisMap[$pSlug] === 1; ?>
                        <input type="checkbox" class="crl-page-real-chk" data-group="<?=$gid?>" data-label="<?=htmlspecialchars($p['label'], ENT_QUOTES)?>" name="page_<?=htmlspecialchars($pSlug)?>" value="1" <?=$pVisible?'checked':''?> <?=$canEdit?'':'disabled'?>>
                    <?php endforeach; ?>
                    </div>
                </td>
            </tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): $key = $r['key']; $type = $r['type']; ?>
            <tr class="crl-grp-<?=$gid?> mis-perm-group" style="<?=$groupHasAny?'':'display:none;'?>">
                <td style="text-align:left;">&nbsp;&nbsp;<?=htmlspecialchars($r['label'])?></td>
                <td><?php if ($type === 'view' || $type === 'ved'): ?>
                        <input type="checkbox" class="mis-view" name="perm_<?=$key?>" value="1" <?=!empty($editPermMap[$key])?'checked':''?> <?=$canEdit?'':'disabled'?>>
                    <?php else: ?><span class="crl-na">&mdash;</span><?php endif; ?></td>
                <td><?php if ($type === 'add'): ?>
                        <input type="checkbox" name="perm_<?=$key?>" value="1" <?=!empty($editPermMap[$key])?'checked':''?> <?=$canEdit?'':'disabled'?>>
                    <?php else: ?><span class="crl-na">&mdash;</span><?php endif; ?></td>
                <td><?php if ($type === 'ved'): ?>
                        <input type="checkbox" class="mis-edit" name="perm_<?=$key?>_edit" value="1" <?=!empty($editPermMap[$key.'_edit'])?'checked':''?> <?=$canEdit?'':'disabled'?>>
                    <?php else: ?><span class="crl-na">&mdash;</span><?php endif; ?></td>
                <td><?php if ($type === 'ved'): ?>
                        <input type="checkbox" class="mis-delete" name="perm_<?=$key?>_delete" value="1" <?=!empty($editPermMap[$key.'_delete'])?'checked':''?> <?=$canEdit?'':'disabled'?>>
                    <?php else: ?><span class="crl-na">&mdash;</span><?php endif; ?></td>
                <td><?php if (isset($r['extra']['login_as'])): ?>
                        <input type="checkbox" name="perm_<?=$key?>_login_as" value="1" <?=!empty($editPermMap[$key.'_login_as'])?'checked':''?> <?=$canEdit?'':'disabled'?>>
                    <?php else: ?><span class="crl-na">&mdash;</span><?php endif; ?></td>
                <td><?php if (isset($r['extra']['toggle_status'])): ?>
                        <input type="checkbox" name="perm_<?=$key?>_toggle_status" value="1" <?=!empty($editPermMap[$key.'_toggle_status'])?'checked':''?> <?=$canEdit?'':'disabled'?>>
                    <?php else: ?><span class="crl-na">&mdash;</span><?php endif; ?></td>
                <td><?php if ($type === 'ved'): ?><input type="checkbox" class="mis-all" <?=$canEdit?'':'disabled'?> title="Tick/untick View+Edit+Delete together"><?php else: ?><span class="crl-na">&mdash;</span><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

/** The CSS this grid needs — emitted once per page that calls renderCompanyRolePermGrid(). */
function renderCompanyRolePermGridStyles(): void
{
    ?>
    <style>
        table.crl-perm-table { width:100%; border-collapse:collapse; font-size:13px; }
        table.crl-perm-table th, table.crl-perm-table td { padding:7px 8px; border-bottom:1px solid #f0f0f0; text-align:center; }
        table.crl-perm-table th:first-child, table.crl-perm-table td:first-child { text-align:left; }
        table.crl-perm-table th { background:#fafafa; position:sticky; top:0; }
        tr.crl-group-row td { background:#f6f3ea; font-weight:700; font-size:12.5px; text-transform:uppercase; letter-spacing:.03em; color:#6b0f1a; padding:9px 8px; cursor:pointer; user-select:none; }
        tr.crl-group-row:hover td { background:#efe9d8; }
        .crl-chevron { display:inline-block; width:14px; font-size:11px; }
        .crl-group-status { float:right; text-transform:none; letter-spacing:0; font-weight:600; font-size:11px; }
        .crl-group-status.customized { color:#b45309; }
        .crl-group-status.default { color:#15803d; }
        td.crl-na { color:#cbd5e1; }
        /* Chip + searchable-checklist picker — same convention already used
           for the Zone/District pickers on ms_edit.php/add-channel-partner.php
           etc, reused here for "which pages show in the sidebar". */
        .lp-wrapper { position: relative; }
        .lp-control { display: flex; align-items: center; min-height: 38px; border: 1px solid #ced4da; border-radius: 4px; background: #fff; padding: 2px 8px; cursor: pointer; user-select: none; }
        .lp-control:hover { border-color: #adb5bd; }
        .lp-control.open { border-color: #80bdff; box-shadow: 0 0 0 0.2rem rgba(0,123,255,.25); }
        .lp-value { flex: 1; display: flex; flex-wrap: wrap; gap: 4px; min-height: 28px; align-items: center; padding: 2px 0; }
        .lp-placeholder { color: #aaa; font-size: 13px; }
        .lp-arrow { margin-left: 6px; display: flex; align-items: center; }
        .lp-chip { display: inline-flex; align-items: center; gap: 4px; background: #e9ecef; border-radius: 3px; padding: 2px 6px; font-size: 12px; max-width: 220px; }
        .lp-chip span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .lp-chip-remove { cursor: pointer; font-size: 15px; line-height: 1; color: #888; flex-shrink: 0; }
        .lp-chip-remove:hover { color: #dc3545; }
        .lp-panel { position: absolute; top: calc(100% + 3px); left: 0; right: 0; background: #fff; border: 1px solid #ced4da; border-radius: 4px; z-index: 1050; box-shadow: 0 4px 16px rgba(0,0,0,.12); display: flex; flex-direction: column; max-height: 260px; }
        .lp-body { overflow-y: auto; flex: 1; }
        .lp-row { display: flex; align-items: center; gap: 8px; padding: 8px 14px; font-size: 13px; border-bottom: 1px solid #f5f5f5; cursor: pointer; }
        .lp-row:last-child { border-bottom: none; }
        .lp-row-selectable { color: #333; }
        .lp-row-selectable:hover { background: #f8f9fa; }
        .lp-row-selected { background: #e8f0fe; color: #1a73e8; font-weight: 500; }
        .lp-row-selected:hover { background: #d2e3fc; }
        .lp-row .lp-check { color: #1a73e8; flex-shrink: 0; font-size: 16px; }
        .lp-empty { padding: 16px; text-align: center; font-size: 13px; color: #aaa; }
        .lp-search-box { padding: 7px 10px; border-bottom: 1px solid #f0f0f0; flex-shrink: 0; display: flex; align-items: center; gap: 6px; }
        .lp-search-box input { flex: 1; border: 1px solid #ced4da; border-radius: 4px; padding: 5px 10px; font-size: 13px; outline: none; font-family: inherit; }
        .lp-search-box input:focus { border-color: #80bdff; box-shadow: 0 0 0 .15rem rgba(0,123,255,.2); }
    </style>
    <?php
}

/** The JS this grid needs (accordion toggle + Select All) — emitted once per page. */
function renderCompanyRolePermGridScript(): void
{
    ?>
    <script>
    function crlSelectAllPages(mode, gridId) {
        gridId = gridId || 'permGrid';
        document.querySelectorAll('#' + gridId + ' input[type=checkbox]').forEach(function (cb) {
            if (cb.classList.contains('mis-all')) { return; }
            if (cb.name && cb.name.indexOf('page_') === 0) {
                // Page-visibility checkboxes: "View Only"/"Full Access" both mean "show every page"; only Clear All hides them.
                cb.checked = (mode !== 'none');
                cb.dispatchEvent(new Event('change'));
                return;
            }
            if (mode === 'all') { cb.checked = true; cb.dispatchEvent(new Event('change')); }
            else if (mode === 'none') { cb.checked = false; cb.dispatchEvent(new Event('change')); }
            else if (mode === 'view') { cb.checked = cb.classList.contains('mis-view') || (!cb.name.endsWith('_edit') && !cb.name.endsWith('_delete') && !cb.name.endsWith('_login_as') && !cb.name.endsWith('_toggle_status')); cb.dispatchEvent(new Event('change')); }
        });
    }
    function crlToggleGroupPages(idx, state) {
        document.querySelectorAll('.crl-grp-' + idx + ' input[name^="page_"]').forEach(function (cb) {
            cb.checked = state;
            cb.dispatchEvent(new Event('change'));
        });
    }

    // Chip + searchable-checklist widget for "which pages show in the
    // sidebar" — same lp-wrapper/lp-control/lp-panel/lp-row pattern already
    // used for Zone/District pickers elsewhere. The real <input
    // type=checkbox name="page_...."> stay in the DOM (hidden) so the form
    // still submits the normal way; this widget only renders/toggles them.
    function crlRenderPagePicker(idx, filterText) {
        filterText = (filterText || '').toLowerCase();
        var checks = document.querySelectorAll('.crl-page-real-chk[data-group="' + idx + '"]');
        var valueEl = document.getElementById('crlPagePickerValue' + idx);
        var bodyEl = document.getElementById('crlPagePickerBody' + idx);
        if (!valueEl || !bodyEl) { return; }
        valueEl.innerHTML = '';
        var anySelected = false;
        checks.forEach(function (cb) {
            if (!cb.checked) { return; }
            anySelected = true;
            var chip = document.createElement('span');
            chip.className = 'lp-chip';
            var label = document.createElement('span'); label.textContent = cb.dataset.label;
            var remove = document.createElement('span'); remove.className = 'lp-chip-remove'; remove.innerHTML = '&times;';
            remove.onclick = function (e) { e.stopPropagation(); cb.checked = false; cb.dispatchEvent(new Event('change')); };
            chip.appendChild(label); chip.appendChild(remove);
            valueEl.appendChild(chip);
        });
        if (!anySelected) {
            var ph = document.createElement('span'); ph.className = 'lp-placeholder'; ph.textContent = '-- no pages selected (all hidden) --';
            valueEl.appendChild(ph);
        }
        bodyEl.innerHTML = '';
        var anyRow = false;
        checks.forEach(function (cb) {
            if (filterText && cb.dataset.label.toLowerCase().indexOf(filterText) === -1) { return; }
            anyRow = true;
            var row = document.createElement('div');
            row.className = 'lp-row lp-row-selectable' + (cb.checked ? ' lp-row-selected' : '');
            if (cb.checked) { row.innerHTML = '<i class="material-icons lp-check" style="font-size:16px;">check</i>'; }
            var label = document.createElement('span'); label.textContent = cb.dataset.label;
            row.appendChild(label);
            row.onclick = function () {
                cb.checked = !cb.checked;
                cb.dispatchEvent(new Event('change'));
            };
            bodyEl.appendChild(row);
        });
        if (!anyRow) { bodyEl.innerHTML = '<div class="lp-empty">No matching pages.</div>'; }
    }
    function crlTogglePagePicker(idx, evt, forceClose) {
        if (evt) { evt.stopPropagation(); }
        var panel = document.getElementById('crlPagePickerPanel' + idx);
        var control = document.getElementById('crlPagePickerControl' + idx);
        var opening = !forceClose && panel.style.display === 'none';
        document.querySelectorAll('.crl-page-picker .lp-panel').forEach(function (p) { p.style.display = 'none'; });
        document.querySelectorAll('.crl-page-picker .lp-control').forEach(function (c) { c.classList.remove('open'); });
        if (opening) { panel.style.display = 'flex'; control.classList.add('open'); }
    }
    document.addEventListener('click', function (e) {
        // Use composedPath(), not e.target.closest() — picking a row rebuilds
        // bodyEl's innerHTML (so the clicked row element itself is removed
        // from the DOM), and by the time this bubbles up to document,
        // e.target.closest() on a now-detached node returns null, making
        // every single pick look like a click "outside" the picker and
        // closing it after exactly one selection. composedPath() captures
        // the path before that mutation happens, so it still finds the
        // .crl-page-picker ancestor correctly.
        var path = (typeof e.composedPath === 'function') ? e.composedPath() : [];
        var insidePicker = path.some(function (el) { return el.classList && el.classList.contains('crl-page-picker'); });
        if (!insidePicker) {
            document.querySelectorAll('.crl-page-picker .lp-panel').forEach(function (p) { p.style.display = 'none'; });
            document.querySelectorAll('.crl-page-picker .lp-control').forEach(function (c) { c.classList.remove('open'); });
        }
    });
    document.querySelectorAll('.crl-page-picker').forEach(function (el) {
        var idx = el.getAttribute('data-group');
        document.querySelectorAll('.crl-page-real-chk[data-group="' + idx + '"]').forEach(function (cb) {
            cb.addEventListener('change', function () { crlRenderPagePicker(idx); });
        });
        crlRenderPagePicker(idx);
    });

    function crlToggleGroup(idx) {
        var chev = document.getElementById('crl-chev-' + idx);
        if (!chev) { return; }
        var opening = chev.getAttribute('data-state') !== 'open';
        document.querySelectorAll('.crl-grp-' + idx).forEach(function (row) { row.style.display = opening ? '' : 'none'; });
        chev.innerHTML = opening ? '&#9660;' : '&#9654;';
        chev.setAttribute('data-state', opening ? 'open' : 'closed');
    }

    // After a role's permissions are JS-filled into a grid (e.g.
    // crlApplyRoleToNewUserGrid() on users_add.php), the section rows whose
    // initial server-render collapsed them (no access at render time) stay
    // collapsed even though they're now checked — this walks every chevron
    // ending in `idSuffix` (so it only ever touches ONE grid instance, even
    // when two copies of this component are on the same page) and opens/
    // closes each section to match whether it actually has anything
    // checked right now.
    function crlAutoExpandGroupsWithAccess(idSuffix) {
        document.querySelectorAll('.crl-chevron[id$="' + idSuffix + '"]').forEach(function (chev) {
            var gid = chev.id.substring('crl-chev-'.length);
            var anyChecked = false;
            document.querySelectorAll('.crl-grp-' + gid + ' input[type=checkbox]').forEach(function (cb) {
                if (cb.checked) { anyChecked = true; }
            });
            var isOpen = chev.getAttribute('data-state') === 'open';
            if (anyChecked !== isOpen) { crlToggleGroup(gid); }
        });
    }
    </script>
    <?php
}

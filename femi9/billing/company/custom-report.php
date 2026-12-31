<?php
// Company-admin "Custom Report" builder — mirrors
// territory-partner/custom-report.php's design exactly (see that file's doc
// comment), but driven by companyCustomReportDefinitions() (company-wide
// data, no TP-scope restriction) instead of the TP's own-scope registry.
// 2026-12-26, user-requested: "TP-க்கு பண்ண மாதிரியே company login-க்கும்
// பண்ணு" — same concept, company-wide data sources.
// 2026-12-26, later same day: restyled to echo the look of the Looker-Studio
// based report builder at bdm.femi9.in/reports the user wanted matched
// (top toolbar with pill buttons, a "Data" side panel with field checkboxes
// and a calculated-fields list, a narrow icon rail to switch Data/Filters,
// a "New calculated field" modal, and an empty-canvas illustration) — the
// underlying engine/AJAX contract (custom-report-data.php, CustomReportEngine.php)
// is unchanged, this is purely the chrome around it. Full drag-and-drop
// multi-chart canvas and the AI chat assistant from that reference are out
// of scope (see CLAUDE.md).
include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('report');
include("config.php");
require_once __DIR__ . '/include/CustomReportDefinitions.php';

$reportDefs = companyCustomReportDefinitions();
$moduleGroups = companyCustomReportModuleGroups();

// Dropdown data for the 'tp_select' / 'district_select' / 'ms_select'
// filter types — company-wide, not scoped to any one TP/DM.
$allTps = $db_conn->query("SELECT id, name FROM territory_partners WHERE deleted_at IS NULL ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);
$allMs  = $db_conn->query("SELECT id, ms_name AS name FROM marketing_staff WHERE deleted_at IS NULL ORDER BY ms_name ASC")->fetch_all(MYSQLI_ASSOC);

$districtDepthRow = $db_conn->query("SELECT depth FROM partner_location_layers WHERE LOWER(layer_name) LIKE 'district%' ORDER BY depth ASC LIMIT 1")->fetch_assoc();
$allDistricts = [];
if ($districtDepthRow) {
    $stmt = $db_conn->prepare("SELECT id, name FROM partner_location_nodes WHERE depth = ? AND is_active = 1 ORDER BY name ASC");
    $stmt->bind_param('i', $districtDepthRow['depth']);
    $stmt->execute();
    $allDistricts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Custom Report : <?php echo $business_name; ?></title>
    <link rel="preconnect" href="https://fonts.gstatic.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css?family=Material+Icons|Material+Icons+Outlined|Material+Icons+Two+Tone|Material+Icons+Round|Material+Icons+Sharp" rel="stylesheet">
    <link href="../../assets/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="../../assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="../../assets/css/main.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="../../assets/images/neptune.png">
    <style>
        :root {
            --crb-accent: #ef5a5a;
            --crb-accent-dark: #d64545;
            --crb-accent-tint: #fdeceb;
            --crb-bg: #f1f3f4;
            --crb-panel: #ffffff;
            --crb-border: #e3e5e8;
            --crb-text: #202124;
            --crb-muted: #70747a;
            --crb-dark: #1b1c1e;
        }
        .crb-app { background: var(--crb-bg); border-radius: 10px; padding: 14px; font-family: 'Poppins', sans-serif; color: var(--crb-text); }
        .crb-app * { box-sizing: border-box; }
        .crb-topbar, .crb-toolbar {
            background: var(--crb-panel); border-radius: 10px; display: flex; align-items: center;
            padding: 12px 16px; margin-bottom: 10px; box-shadow: 0 1px 2px rgba(0,0,0,.06); flex-wrap: wrap; gap: 10px;
        }
        .crb-topbar { justify-content: space-between; }
        .crb-topbar-left { display: flex; align-items: center; gap: 12px; }
        .crb-icon-btn {
            width: 36px; height: 36px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
            color: var(--crb-muted); cursor: pointer; border: none; background: transparent;
        }
        .crb-icon-btn:hover { background: #f1f3f4; color: var(--crb-text); }
        .crb-title-text { font-size: 18px; font-weight: 600; line-height: 1.2; }
        .crb-title-sub { font-size: 12px; color: var(--crb-muted); }
        .crb-topbar-right { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .crb-pill {
            display: inline-flex; align-items: center; gap: 6px; border-radius: 20px; border: 1px solid transparent;
            padding: 8px 16px; font-size: 13px; font-weight: 600; cursor: pointer; white-space: nowrap; text-decoration: none;
        }
        .crb-pill .material-icons-outlined { font-size: 17px; }
        .crb-pill-ghost { background: #fff; border-color: var(--crb-border); color: var(--crb-muted); }
        .crb-pill-ghost:hover { background: #f8f9fa; color: var(--crb-text); }
        .crb-pill-tint { background: var(--crb-accent-tint); color: var(--crb-accent); }
        .crb-pill-tint:hover { background: #fbdedc; }
        .crb-pill-dark { background: var(--crb-dark); color: #fff; }
        .crb-pill-dark:hover { background: #000; color: #fff; }
        .crb-pill-accent { background: var(--crb-accent); color: #fff; }
        .crb-pill-accent:hover { background: var(--crb-accent-dark); color: #fff; }
        .crb-pill[disabled], .crb-pill.crb-disabled { opacity: .5; pointer-events: none; }
        .crb-toolbar-group { display: flex; align-items: center; gap: 8px; }
        .crb-toolbar-label { font-size: 12px; color: var(--crb-muted); font-weight: 600; }
        .crb-select {
            border: 1px solid var(--crb-border); border-radius: 8px; padding: 7px 10px; font-size: 13px;
            background: #fff; color: var(--crb-text); min-width: 180px;
        }
        .crb-body { display: flex; gap: 10px; align-items: flex-start; }
        .crb-canvas {
            flex: 1 1 auto; min-width: 0; background: var(--crb-panel); border-radius: 10px; min-height: 480px;
            box-shadow: 0 1px 2px rgba(0,0,0,.06); padding: 20px; position: relative;
            background-image: radial-gradient(#e7e9eb 1px, transparent 1px); background-size: 14px 14px;
        }
        .crb-empty { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; color: var(--crb-muted); }
        .crb-empty .material-icons-outlined { font-size: 44px; color: #c7cace; margin-bottom: 10px; }
        .crb-empty .crb-empty-title { font-size: 18px; color: var(--crb-text); margin-bottom: 4px; }
        .crb-empty .crb-empty-sub { font-size: 12px; max-width: 320px; }
        .crb-chart-wrap, .crb-table-wrap { background: #fff; border-radius: 8px; padding: 14px; position: relative; z-index: 1; margin-bottom: 14px; }
        .crb-sidepanel {
            width: 320px; flex: 0 0 320px; background: var(--crb-panel); border-radius: 10px; box-shadow: 0 1px 2px rgba(0,0,0,.06);
            padding: 16px; max-height: 620px; overflow-y: auto;
        }
        .crb-panel-header { display: flex; align-items: center; gap: 8px; font-weight: 600; font-size: 15px; margin-bottom: 14px; }
        .crb-panel-header .material-icons-outlined { color: var(--crb-accent); }
        .crb-search { display: flex; align-items: center; gap: 6px; background: #f1f3f4; border-radius: 8px; padding: 8px 10px; margin-bottom: 14px; }
        .crb-search .material-icons-outlined { font-size: 18px; color: var(--crb-muted); }
        .crb-search input { border: none; background: transparent; outline: none; font-size: 13px; width: 100%; }
        .crb-group-head { display: flex; align-items: center; gap: 6px; font-weight: 600; font-size: 13px; margin-bottom: 8px; }
        .crb-group-head .crb-chevron { font-size: 18px; color: var(--crb-muted); cursor: pointer; }
        .crb-count-badge { margin-left: auto; background: #f1f3f4; color: var(--crb-muted); font-size: 11px; font-weight: 700; border-radius: 10px; padding: 1px 8px; }
        .crb-calc-group { border-bottom: 1px solid var(--crb-border); padding-bottom: 14px; margin-bottom: 14px; }
        .crb-add-calc-link { background: none; border: none; color: var(--crb-accent); font-size: 13px; font-weight: 600; padding: 0; cursor: pointer; }
        .crb-add-calc-link:hover { text-decoration: underline; }
        .crb-add-calc-link.crb-disabled { color: var(--crb-muted); cursor: not-allowed; text-decoration: none; }
        .crb-calc-item { display: flex; align-items: center; gap: 6px; font-size: 12.5px; background: #f8f9fa; border-radius: 6px; padding: 6px 8px; margin-bottom: 6px; }
        .crb-calc-item .crb-calc-item-name { flex: 1; font-weight: 600; }
        .crb-calc-item .crb-calc-item-formula { color: var(--crb-muted); font-family: monospace; font-size: 11px; }
        .crb-calc-item .crb-calc-remove { cursor: pointer; color: var(--crb-muted); }
        .crb-calc-item .crb-calc-remove:hover { color: var(--crb-accent); }
        .crb-field-list { display: flex; flex-direction: column; gap: 2px; }
        .crb-field-chip { display: flex; align-items: center; gap: 8px; padding: 7px 6px; border-radius: 6px; font-size: 13px; }
        .crb-field-chip:hover { background: #f8f9fa; }
        .crb-field-chip .crb-field-type { margin-left: auto; font-size: 10px; text-transform: uppercase; color: var(--crb-muted); background: #f1f3f4; border-radius: 4px; padding: 1px 6px; }
        .crb-field-chip-inert { opacity: .45; }
        .crb-fields-note { font-size: 11.5px; color: var(--crb-muted); background: #fff8e6; border: 1px solid #f3e2a5; border-radius: 6px; padding: 7px 9px; margin-bottom: 8px; }
        .crb-filter-list > div { margin-bottom: 14px; }
        .crb-filter-list label { font-size: 12px; font-weight: 600; color: var(--crb-muted); display: block; margin-bottom: 4px; }
        .crb-filter-list .form-control { font-size: 13px; }
        .crb-date-presets { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
        .crb-date-preset-btn { font-size: 11.5px; font-weight: 600; padding: 4px 10px; border-radius: 12px; border: 1px solid var(--crb-border); background: #fff; color: var(--crb-muted); cursor: pointer; }
        .crb-date-preset-btn:hover { background: var(--crb-accent-tint); color: var(--crb-accent); border-color: var(--crb-accent-tint); }
        .crb-rail { width: 76px; flex: 0 0 76px; display: flex; flex-direction: column; gap: 10px; }
        .crb-rail-btn {
            background: var(--crb-panel); border: none; border-radius: 10px; box-shadow: 0 1px 2px rgba(0,0,0,.06);
            padding: 12px 6px; display: flex; flex-direction: column; align-items: center; gap: 4px; cursor: pointer;
            color: var(--crb-muted); font-size: 10.5px; font-weight: 600; text-decoration: none;
        }
        .crb-rail-btn .material-icons-outlined { font-size: 20px; }
        .crb-rail-btn.active, .crb-rail-btn:hover { background: var(--crb-accent-tint); color: var(--crb-accent); }
        #crbPreviewTable th { white-space: nowrap; background: var(--crb-dark); color: #fff; font-size: 12px; }
        #crbPreviewTable td { white-space: nowrap; font-size: 12.5px; }
        .crb-totals-row td { background: var(--crb-accent-tint); border-top: 2px solid var(--crb-accent); position: sticky; bottom: 0; }
        .crb-modal-backdrop { position: fixed; inset: 0; background: rgba(0,0,0,.45); z-index: 2000; display: flex; align-items: center; justify-content: center; }
        .crb-modal { background: #fff; border-radius: 10px; width: 480px; max-width: 92vw; max-height: 86vh; overflow-y: auto; box-shadow: 0 10px 40px rgba(0,0,0,.25); }
        .crb-modal-head { display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; border-bottom: 1px solid var(--crb-border); font-weight: 600; }
        .crb-modal-head button { background: none; border: none; font-size: 20px; color: var(--crb-muted); cursor: pointer; }
        .crb-modal-body { padding: 18px 20px; }
        .crb-modal-body label { font-size: 12px; font-weight: 600; color: var(--crb-muted); display: block; margin: 14px 0 6px; }
        .crb-modal-body label:first-child { margin-top: 0; }
        .crb-modal-input { width: 100%; border: 1px solid var(--crb-border); border-radius: 8px; padding: 9px 10px; font-size: 13px; }
        .crb-formula-box { font-family: monospace; min-height: 70px; resize: vertical; }
        .crb-op-row { display: flex; flex-wrap: wrap; gap: 6px; }
        .crb-op-btn { border: 1px solid var(--crb-border); background: #f8f9fa; border-radius: 6px; padding: 5px 12px; font-family: monospace; font-size: 13px; cursor: pointer; }
        .crb-op-btn:hover { background: #f1f3f4; }
        .crb-modal-foot { display: flex; justify-content: flex-end; gap: 8px; padding: 14px 20px; border-top: 1px solid var(--crb-border); }
        @media (max-width: 991px) {
            .crb-body { flex-direction: column; }
            .crb-sidepanel, .crb-rail { width: 100%; flex: 1 1 auto; }
            .crb-rail { flex-direction: row; }
        }
        .crb-chart-menu-wrap { position: relative; }
        .crb-chart-menu {
            position: absolute; top: calc(100% + 8px); left: 0; z-index: 1500; background: #fff; border-radius: 10px;
            box-shadow: 0 10px 40px rgba(0,0,0,.2); padding: 16px; width: 430px; max-height: 420px; overflow-y: auto;
        }
        .crb-chart-menu-heading { font-size: 11px; font-weight: 700; color: var(--crb-muted); letter-spacing: .04em; margin-bottom: 10px; }
        .crb-chart-menu-section + .crb-chart-menu-section { margin-top: 16px; }
        .crb-chart-menu-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
        .crb-chart-opt {
            display: flex; flex-direction: column; align-items: center; gap: 6px; border: 1px solid var(--crb-border); background: #f8f9fa;
            border-radius: 8px; padding: 12px 6px; font-size: 11.5px; cursor: pointer; text-align: center; position: relative;
        }
        .crb-chart-opt .material-icons-outlined { color: var(--crb-accent); font-size: 20px; }
        .crb-chart-opt:hover { background: var(--crb-accent-tint); border-color: var(--crb-accent); }
        .crb-chart-opt.active { background: var(--crb-accent-tint); border-color: var(--crb-accent); }
        .crb-chart-opt-disabled { opacity: .55; cursor: not-allowed; }
        .crb-chart-opt-disabled .material-icons-outlined { color: var(--crb-muted); }
        .crb-chart-opt-disabled:hover { background: #f8f9fa; border-color: var(--crb-border); }
        .crb-chart-opt em { position: absolute; top: 4px; right: 6px; font-style: normal; font-size: 8px; background: #e3e5e8; color: var(--crb-muted); border-radius: 6px; padding: 0 4px; }
        .crb-scorecard { display: none; flex-direction: column; align-items: center; justify-content: center; padding: 40px 10px; }
        .crb-scorecard .crb-scorecard-value { font-size: 42px; font-weight: 700; color: var(--crb-text); }
        .crb-scorecard .crb-scorecard-label { font-size: 13px; color: var(--crb-muted); margin-top: 6px; text-align: center; }
        .crb-ranked-row { display: flex; align-items: center; gap: 10px; padding: 7px 4px; border-bottom: 1px solid var(--crb-border); }
        .crb-ranked-rank { width: 22px; font-weight: 700; color: var(--crb-muted); font-size: 12.5px; flex-shrink: 0; }
        .crb-ranked-label { width: 220px; flex-shrink: 0; font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .crb-ranked-bar-wrap { flex: 1; background: #f1f2f4; border-radius: 4px; height: 18px; position: relative; }
        .crb-ranked-bar { height: 100%; border-radius: 4px; background: var(--crb-accent); }
        .crb-ranked-value { width: 110px; text-align: right; font-size: 12.5px; font-weight: 600; flex-shrink: 0; }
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

                    <div class="crb-app">
                        <div class="crb-topbar">
                            <div class="crb-topbar-left">
                                <a href="dashboard.php" class="crb-icon-btn"><i class="material-icons-outlined">arrow_back</i></a>
                                <div>
                                    <div class="crb-title-text">Custom Report</div>
                                    <div class="crb-title-sub" id="crbStatus">Pick a data source, tick fields, then Preview.</div>
                                </div>
                            </div>
                            <div class="crb-topbar-right">
                                <button type="button" class="crb-pill crb-pill-ghost" id="crbResetBtn"><i class="material-icons-outlined">restart_alt</i> Reset</button>
                                <a href="#" id="crbDownloadBtn" class="crb-pill crb-download-link crb-pill-accent" style="display:none;"><i class="material-icons-outlined">file_download</i> Download Excel</a>
                                <button type="button" class="crb-pill crb-pill-dark" id="crbPreviewBtn"><i class="material-icons-outlined">visibility</i> Preview</button>
                            </div>
                        </div>

                        <div class="crb-toolbar">
                            <div class="crb-toolbar-group">
                                <label class="crb-toolbar-label">Report</label>
                                <select id="crbReportSelect" class="crb-select">
                                    <?php foreach ($reportDefs as $key => $def): ?>
                                        <option value="<?php echo htmlspecialchars($key); ?>"><?php echo htmlspecialchars($def['label']); ?></option>
                                    <?php endforeach; ?>
                                    <?php if ($moduleGroups): ?>
                                        <optgroup label="Combined (pick your own modules)">
                                            <?php foreach ($moduleGroups as $key => $group): ?>
                                                <option value="<?php echo htmlspecialchars($key); ?>"><?php echo htmlspecialchars($group['label']); ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <button type="button" class="crb-pill crb-pill-tint" id="crbOpenCalcBtn"><i class="material-icons-outlined">functions</i> Calculated field</button>
                            <div class="crb-chart-menu-wrap">
                                <button type="button" class="crb-pill crb-pill-tint" id="crbAddChartBtn"><i class="material-icons-outlined">insert_chart_outlined</i> Add a chart <i class="material-icons-outlined" style="font-size:16px;">arrow_drop_down</i></button>
                                <div class="crb-chart-menu" id="crbChartMenu" style="display:none;">
                                    <div class="crb-chart-menu-section">
                                        <div class="crb-chart-menu-heading">NUMBERS &amp; TABLES</div>
                                        <div class="crb-chart-menu-grid">
                                            <button type="button" class="crb-chart-opt active" data-viz="table"><i class="material-icons-outlined">table_chart</i><span>Table</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="pivot_table"><i class="material-icons-outlined">table_chart</i><span>Pivot table</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="scorecard"><i class="material-icons-outlined">insights</i><span>Scorecard</span></button>
                                            <button type="button" class="crb-chart-opt crb-chart-opt-disabled" disabled><i class="material-icons-outlined">insert_chart_outlined</i><span>AI summary</span><em>Soon</em></button>
                                            <button type="button" class="crb-chart-opt" data-viz="ranked_list"><i class="material-icons-outlined">leaderboard</i><span>Ranked list</span></button>
                                        </div>
                                    </div>
                                    <div class="crb-chart-menu-section">
                                        <div class="crb-chart-menu-heading">CHARTS</div>
                                        <div class="crb-chart-menu-grid">
                                            <button type="button" class="crb-chart-opt" data-viz="column"><i class="material-icons-outlined">bar_chart</i><span>Column chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="bar"><i class="material-icons-outlined">bar_chart</i><span>Bar chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="stacked_column"><i class="material-icons-outlined">stacked_bar_chart</i><span>Stacked column</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="stacked_bar"><i class="material-icons-outlined">stacked_bar_chart</i><span>Stacked bar</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="line"><i class="material-icons-outlined">show_chart</i><span>Line chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="area"><i class="material-icons-outlined">show_chart</i><span>Area chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="pie"><i class="material-icons-outlined">pie_chart</i><span>Pie chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="donut"><i class="material-icons-outlined">donut_small</i><span>Donut chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="combo"><i class="material-icons-outlined">insert_chart_outlined</i><span>Combo (bars+line)</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="scatter"><i class="material-icons-outlined">insert_chart_outlined</i><span>Scatter chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="bubble"><i class="material-icons-outlined">insert_chart_outlined</i><span>Bubble chart</span></button>
                                            <button type="button" class="crb-chart-opt" data-viz="radar"><i class="material-icons-outlined">insert_chart_outlined</i><span>Radar chart</span></button>
                                            <button type="button" class="crb-chart-opt crb-chart-opt-disabled" disabled><i class="material-icons-outlined">insert_chart_outlined</i><span>Gauge</span><em>Soon</em></button>
                                            <button type="button" class="crb-chart-opt crb-chart-opt-disabled" disabled><i class="material-icons-outlined">insert_chart_outlined</i><span>Funnel</span><em>Soon</em></button>
                                            <button type="button" class="crb-chart-opt crb-chart-opt-disabled" disabled><i class="material-icons-outlined">insert_chart_outlined</i><span>Treemap</span><em>Soon</em></button>
                                            <button type="button" class="crb-chart-opt crb-chart-opt-disabled" disabled><i class="material-icons-outlined">insert_chart_outlined</i><span>Waterfall</span><em>Soon</em></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="crb-toolbar-group">
                                <label class="crb-toolbar-label">Split by</label>
                                <select id="crbGroupBySelect" class="crb-select">
                                    <option value="">No grouping — show every row</option>
                                </select>
                            </div>
                        </div>

                        <div class="crb-body">
                            <div class="crb-canvas" id="crbCanvas">
                                <div class="crb-empty" id="crbEmptyState">
                                    <i class="material-icons-outlined">insert_chart_outlined</i>
                                    <div class="crb-empty-title">This report is empty</div>
                                    <div class="crb-empty-sub">Tick fields from the Data panel on the right, set any filters you need, then click <b>Preview</b>.</div>
                                </div>
                                <div class="crb-chart-wrap" id="crbChartSection" style="display:none;">
                                    <canvas id="crbChart" height="90"></canvas>
                                </div>
                                <div class="crb-chart-wrap crb-scorecard" id="crbScorecard"></div>
                                <div class="crb-chart-wrap" id="crbRankedList" style="display:none;"></div>
                                <div class="crb-table-wrap" id="crbTableWrap" style="display:none;">
                                    <div class="table-responsive">
                                        <table id="crbPreviewTable" class="table table-bordered table-sm mb-0">
                                            <thead><tr id="crbPreviewHead"></tr></thead>
                                            <tbody id="crbPreviewBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>

                            <div class="crb-sidepanel" id="crbPanelData">
                                <div class="crb-panel-header"><i class="material-icons-outlined">table_chart</i> Data</div>
                                <div class="crb-search"><i class="material-icons-outlined">search</i><input type="text" id="crbFieldSearch" placeholder="Search fields..."></div>
                                <div class="crb-field-group" id="crbModulesPanel" style="display:none;">
                                    <div class="crb-group-head"><span>Modules — tick what to combine in</span></div>
                                    <div id="crbModuleList" class="crb-field-list"></div>
                                </div>
                                <div class="crb-calc-group">
                                    <div class="crb-group-head"><span>Calculated fields</span><span class="crb-count-badge" id="crbCalcCount">0</span></div>
                                    <div id="crbCalcList"></div>
                                    <button type="button" class="crb-add-calc-link" id="crbAddCalcBtn">+ Add a calculated field</button>
                                </div>
                                <div class="crb-field-group">
                                    <div class="crb-group-head">
                                        <span>Fields</span><span class="crb-count-badge" id="crbFieldCount">0</span>
                                        <span style="margin-left:auto;font-weight:400;font-size:12px;">
                                            <a href="#" id="crbSelectAllFields" style="color:var(--crb-accent);text-decoration:none;">All</a>
                                            <span style="color:var(--crb-muted);">&middot;</span>
                                            <a href="#" id="crbSelectNoFields" style="color:var(--crb-accent);text-decoration:none;">None</a>
                                        </span>
                                    </div>
                                    <div id="crbFieldsGroupedNote" class="crb-fields-note" style="display:none;">Split By is active — only <strong>Number</strong> fields below matter now (they decide which columns get summed); the rest are ignored until you clear Split By.</div>
                                    <div id="crbFields" class="crb-field-list"></div>
                                </div>
                            </div>

                            <div class="crb-sidepanel" id="crbPanelFilters" style="display:none;">
                                <div class="crb-panel-header"><i class="material-icons-outlined">filter_alt</i> Filters</div>
                                <div id="crbDatePresets" class="crb-date-presets" style="display:none;"></div>
                                <div id="crbFilters" class="crb-filter-list"></div>
                            </div>

                            <div class="crb-rail">
                                <button type="button" class="crb-rail-btn active" data-panel="crbPanelData"><i class="material-icons-outlined">table_chart</i><span>Data</span></button>
                                <button type="button" class="crb-rail-btn" data-panel="crbPanelFilters"><i class="material-icons-outlined">filter_alt</i><span>Filters</span></button>
                                <a href="#" class="crb-rail-btn crb-download-link" id="crbRailDownload" style="display:none;"><i class="material-icons-outlined">download</i><span>Export</span></a>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>
</div>

<div class="crb-modal-backdrop" id="crbCalcModalBackdrop" style="display:none;">
    <div class="crb-modal">
        <div class="crb-modal-head"><span>New calculated field</span><button type="button" id="crbCalcModalClose">&times;</button></div>
        <div class="crb-modal-body">
            <label>Field name</label>
            <input type="text" id="crbCalcNameInput" class="crb-modal-input" placeholder="e.g. Net Amount">
            <label>Insert a metric</label>
            <select id="crbCalcMetricSelect" class="crb-modal-input">
                <option value="">Choose a metric to add...</option>
            </select>
            <label>Insert an operator</label>
            <div class="crb-op-row">
                <button type="button" class="crb-op-btn" data-op="+">+</button>
                <button type="button" class="crb-op-btn" data-op="-">-</button>
                <button type="button" class="crb-op-btn" data-op="*">*</button>
                <button type="button" class="crb-op-btn" data-op="/">/</button>
                <button type="button" class="crb-op-btn" data-op="(">(</button>
                <button type="button" class="crb-op-btn" data-op=")">)</button>
            </div>
            <label>Formula</label>
            <textarea id="crbCalcFormulaInput" class="crb-modal-input crb-formula-box" placeholder="Type a formula, or add metrics and operators above."></textarea>
        </div>
        <div class="crb-modal-foot">
            <button type="button" class="crb-pill crb-pill-ghost" id="crbCalcCancelBtn">Cancel</button>
            <button type="button" class="crb-pill crb-pill-dark" id="crbCalcSaveBtn">Save field</button>
        </div>
    </div>
</div>

<script>
const CRB_REPORTS = <?php echo json_encode($reportDefs); ?>;
const CRB_MODULE_GROUPS = <?php echo json_encode($moduleGroups); ?>;
const CRB_DISTRICTS = <?php echo json_encode($allDistricts); ?>;
const CRB_TPS = <?php echo json_encode($allTps); ?>;
const CRB_MS = <?php echo json_encode($allMs); ?>;
</script>

<script src="../../assets/plugins/jquery/jquery-3.5.1.min.js"></script>
<script src="../../assets/plugins/bootstrap/js/popper.min.js"></script>
<script src="../../assets/plugins/bootstrap/js/bootstrap.min.js"></script>
<script src="../../assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
<script src="../../assets/plugins/pace/pace.min.js"></script>
<script src="../../assets/js/main.min.js"></script>
<script src="../../assets/js/custom.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
let crbChart = null;
let crbCalcFields = []; // [{name, formula}] — built via the modal, not inline rows
let crbVizType = 'table'; // one of the crb-chart-opt[data-viz] values — see crbRenderViz()
let crbLastResult = null; // cached last preview response, so switching chart type re-renders without a new request

function crbRenderFieldsAndFilters() {
    const key = $('#crbReportSelect').val();
    crbCalcFields = [];
    crbRenderCalcList();

    if (CRB_MODULE_GROUPS[key]) {
        crbRenderModuleGroupUI(key);
        crbVizType = 'table';
        crbLastResult = null;
        $('.crb-chart-opt[data-viz]').removeClass('active');
        $('.crb-chart-opt[data-viz="table"]').addClass('active');
        crbResetCanvas();
        return;
    }
    $('#crbModulesPanel').hide();
    $('#crbOpenCalcBtn, #crbAddCalcBtn').removeClass('crb-disabled');
    $('#crbGroupBySelect').prop('disabled', false);

    const def = CRB_REPORTS[key];

    const $fields = $('#crbFields').empty();
    Object.keys(def.fields).forEach(function (fk) {
        const f = def.fields[fk];
        $fields.append(
            '<label class="crb-field-chip" data-type="' + f.type + '"><input type="checkbox" class="crb-field-cb" value="' + fk + '" checked> ' +
            f.label + '<span class="crb-field-type">' + f.type + '</span></label>'
        );
    });
    $('#crbFieldCount').text(Object.keys(def.fields).length);

    // Quick date-range presets — shown whenever a report has the usual
    // date_from/date_to filter pair (every report so far does), so picking
    // "This Month" etc. fills both inputs in one click instead of typing two
    // dates. 2026-12-26, user-requested: make Custom Report "romba easy ah,
    // user friendly ah".
    const $presets = $('#crbDatePresets').empty();
    if (def.filters.date_from && def.filters.date_to) {
        [
            ['Today', 0, 0], ['Yesterday', -1, -1], ['Last 7 Days', -6, 0],
            ['This Month', 'month-start', 0], ['Last Month', 'last-month-start', 'last-month-end'],
        ].forEach(function (p) {
            $presets.append('<button type="button" class="crb-date-preset-btn" data-from="' + p[1] + '" data-to="' + p[2] + '">' + p[0] + '</button>');
        });
        $presets.show();
    } else {
        $presets.hide();
    }

    const $filters = $('#crbFilters').empty();
    Object.keys(def.filters).forEach(function (fk) {
        const f = def.filters[fk];
        let input = '';
        if (f.type === 'date') {
            input = '<input type="date" class="form-control crb-filter-input" data-key="' + fk + '">';
        } else if (f.type === 'district_select') {
            let opts = '<option value="">All Districts</option>';
            CRB_DISTRICTS.forEach(function (d) { opts += '<option value="' + d.id + '">' + d.name + '</option>'; });
            input = '<select class="form-control crb-filter-input" data-key="' + fk + '">' + opts + '</select>';
        } else if (f.type === 'tp_select') {
            let opts = '<option value="">All Territory Partners</option>';
            CRB_TPS.forEach(function (t) { opts += '<option value="' + t.id + '">' + t.name + '</option>'; });
            input = '<select class="form-control crb-filter-input" data-key="' + fk + '">' + opts + '</select>';
        } else if (f.type === 'ms_select') {
            let opts = '<option value="">All DMs</option>';
            CRB_MS.forEach(function (t) { opts += '<option value="' + t.id + '">' + t.name + '</option>'; });
            input = '<select class="form-control crb-filter-input" data-key="' + fk + '">' + opts + '</select>';
        } else if (f.type === 'select') {
            let opts = '<option value="">All</option>';
            Object.keys(f.options).forEach(function (ok) { opts += '<option value="' + ok + '">' + f.options[ok] + '</option>'; });
            input = '<select class="form-control crb-filter-input" data-key="' + fk + '">' + opts + '</select>';
        } else {
            input = '<input type="text" class="form-control crb-filter-input" data-key="' + fk + '" placeholder="' + f.label + '">';
        }
        $filters.append('<div><label>' + f.label + '</label>' + input + '</div>');
    });

    // Group By can only be a string-type field; Calculated Fields can only
    // reference number-type fields — both whitelists come straight from the
    // report definition, same as Fields/Filters above.
    const $groupBy = $('#crbGroupBySelect').empty().append('<option value="">No grouping — show every row</option>');
    const $metric = $('#crbCalcMetricSelect').empty().append('<option value="">Choose a metric to add...</option>');
    Object.keys(def.fields).forEach(function (fk) {
        const f = def.fields[fk];
        if (f.type === 'string') { $groupBy.append('<option value="' + fk + '">' + f.label + '</option>'); }
        if (f.type === 'number') { $metric.append('<option value="' + fk + '">' + f.label + ' (' + fk + ')</option>'); }
    });
    crbToggleGroupBy();
    crbVizType = 'table';
    crbLastResult = null;
    $('.crb-chart-opt[data-viz]').removeClass('active');
    $('.crb-chart-opt[data-viz="table"]').addClass('active');
    crbResetCanvas();
}

// Module-group mode (2026-12-28, "oru report la multiple modules" — the
// user picks which modules to combine, not a fixed report): Group By /
// Calculated Fields are disabled (the row grain is already one-per-entity),
// Filters becomes a shared date range plus the group's own base filters, and
// Fields shows the base fields plus whichever ticked modules' fields.
function crbRenderModuleGroupUI(key) {
    const group = CRB_MODULE_GROUPS[key];

    $('#crbOpenCalcBtn, #crbAddCalcBtn').addClass('crb-disabled');
    $('#crbGroupBySelect').empty().append('<option value="">Not available for Combined reports</option>').prop('disabled', true);
    $('#crbFieldsGroupedNote').hide();

    const $modules = $('#crbModuleList').empty();
    Object.keys(group.modules).forEach(function (mk) {
        $modules.append(
            '<label class="crb-field-chip"><input type="checkbox" class="crb-module-cb" value="' + mk + '"> ' + group.modules[mk].label + '</label>'
        );
    });
    $('#crbModulesPanel').show();
    $('.crb-module-cb').off('change').on('change', function () { crbRenderModuleGroupFields(key); });
    crbRenderModuleGroupFields(key);

    $('#crbDatePresets').hide();
    const $filters = $('#crbFilters').empty();
    $filters.append('<div><label>From Date</label><input type="date" class="form-control crb-filter-input" data-key="date_from"></div>');
    $filters.append('<div><label>To Date</label><input type="date" class="form-control crb-filter-input" data-key="date_to"></div>');
    Object.keys(group.filters || {}).forEach(function (fk) {
        const f = group.filters[fk];
        let input = '';
        if (f.type === 'select') {
            let opts = '<option value="">All</option>';
            Object.keys(f.options).forEach(function (ok) { opts += '<option value="' + ok + '">' + f.options[ok] + '</option>'; });
            input = '<select class="form-control crb-filter-input" data-key="' + fk + '">' + opts + '</select>';
        } else {
            input = '<input type="text" class="form-control crb-filter-input" data-key="' + fk + '" placeholder="' + f.label + '">';
        }
        $filters.append('<div><label>' + f.label + '</label>' + input + '</div>');
    });
}

function crbRenderModuleGroupFields(key) {
    const group = CRB_MODULE_GROUPS[key];
    const checkedModules = $('.crb-module-cb:checked').map(function () { return $(this).val(); }).get();

    const allFields = Object.assign({}, group.base_fields);
    checkedModules.forEach(function (mk) { Object.assign(allFields, group.modules[mk].fields); });

    const $fields = $('#crbFields').empty();
    Object.keys(allFields).forEach(function (fk) {
        const f = allFields[fk];
        $fields.append(
            '<label class="crb-field-chip" data-type="' + f.type + '"><input type="checkbox" class="crb-field-cb" value="' + fk + '" checked> ' +
            f.label + '<span class="crb-field-type">' + f.type + '</span></label>'
        );
    });
    $('#crbFieldCount').text(Object.keys(allFields).length);
}

$('#crbSelectAllFields').on('click', function (e) { e.preventDefault(); $('.crb-field-cb').prop('checked', true); });
$('#crbSelectNoFields').on('click', function (e) { e.preventDefault(); $('.crb-field-cb').prop('checked', false); });

function crbFmtDate(d) {
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
$(document).on('click', '.crb-date-preset-btn', function () {
    const fromTok = $(this).data('from'), toTok = $(this).data('to');
    const today = new Date();
    function resolve(tok) {
        if (tok === 'month-start') { return new Date(today.getFullYear(), today.getMonth(), 1); }
        if (tok === 'last-month-start') { return new Date(today.getFullYear(), today.getMonth() - 1, 1); }
        if (tok === 'last-month-end') { return new Date(today.getFullYear(), today.getMonth(), 0); }
        const d = new Date(today); d.setDate(d.getDate() + parseInt(tok, 10)); return d;
    }
    $('.crb-filter-input[data-key="date_from"]').val(crbFmtDate(resolve(fromTok)));
    $('.crb-filter-input[data-key="date_to"]').val(crbFmtDate(resolve(toTok)));
});

$('#crbAddChartBtn').on('click', function (e) {
    e.stopPropagation();
    $('#crbChartMenu').toggle();
});
$(document).on('click', function (e) {
    if (!$(e.target).closest('.crb-chart-menu-wrap').length) { $('#crbChartMenu').hide(); }
});
$('.crb-chart-opt[data-viz]').on('click', function () {
    crbVizType = $(this).data('viz');
    $('.crb-chart-opt[data-viz]').removeClass('active');
    $(this).addClass('active');
    $('#crbChartMenu').hide();
    if (crbLastResult) {
        crbRenderViz(crbLastResult);
    } else {
        // Nothing previewed yet — picking a chart type should still do
        // something visible instead of silently sitting on the empty state.
        $('#crbPreviewBtn').trigger('click');
    }
});

function crbToggleGroupBy() {
    // Calculated fields aren't combined with Group By (see
    // buildCustomReportGroupedQuery()'s own doc comment) — disable rather
    // than silently ignore, so it's clear why they stopped applying.
    const grouped = $('#crbGroupBySelect').val() !== '';
    $('#crbOpenCalcBtn').toggleClass('crb-disabled', grouped);
    $('#crbAddCalcBtn').toggleClass('crb-disabled', grouped);

    // 2026-12-26, user-reported ("ethuvumey panna mudiyala" — ticking/
    // unticking these does nothing): buildCustomReportGroupedQuery() only
    // ever uses NUMBER-type selected fields (to decide what gets summed) —
    // it always outputs the Group By column itself plus row_count
    // regardless of what's ticked, so ticking/unticking a string/date field
    // while grouped visibly did nothing, with no explanation. Grey those
    // out and say why, instead of leaving them clickable but inert.
    $('#crbFieldsGroupedNote').toggle(grouped);
    $('#crbFields .crb-field-chip').each(function () {
        const isNumber = $(this).data('type') === 'number';
        $(this).toggleClass('crb-field-chip-inert', grouped && !isNumber);
        $(this).find('.crb-field-cb').prop('disabled', grouped && !isNumber);
    });
}

function crbRenderCalcList() {
    const $list = $('#crbCalcList').empty();
    crbCalcFields.forEach(function (cf, idx) {
        $list.append(
            '<div class="crb-calc-item" data-idx="' + idx + '">' +
            '<span class="crb-calc-item-name">' + $('<div>').text(cf.name).html() + '</span>' +
            '<span class="crb-calc-item-formula">' + $('<div>').text(cf.formula).html() + '</span>' +
            '<i class="material-icons-outlined crb-calc-remove" style="font-size:16px;">close</i>' +
            '</div>'
        );
    });
    $('#crbCalcCount').text(crbCalcFields.length);
}
$('#crbCalcList').on('click', '.crb-calc-remove', function () {
    const idx = $(this).closest('.crb-calc-item').data('idx');
    crbCalcFields.splice(idx, 1);
    crbRenderCalcList();
});

function crbOpenCalcModal() {
    if ($('#crbGroupBySelect').val() !== '') { return; } // disabled while grouped
    $('#crbCalcNameInput').val('');
    $('#crbCalcMetricSelect').val('');
    $('#crbCalcFormulaInput').val('');
    $('#crbCalcModalBackdrop').css('display', 'flex');
}
$('#crbOpenCalcBtn, #crbAddCalcBtn').on('click', crbOpenCalcModal);
$('#crbCalcModalClose, #crbCalcCancelBtn').on('click', function () { $('#crbCalcModalBackdrop').hide(); });
$('#crbCalcMetricSelect').on('change', function () {
    const v = $(this).val();
    if (v) {
        const $f = $('#crbCalcFormulaInput');
        $f.val(($f.val() ? $f.val() + ' ' : '') + v);
        $(this).val('');
    }
});
$('.crb-op-row').on('click', '.crb-op-btn', function () {
    const $f = $('#crbCalcFormulaInput');
    $f.val(($f.val() ? $f.val() + ' ' : '') + $(this).data('op'));
});
$('#crbCalcSaveBtn').on('click', function () {
    const name = $('#crbCalcNameInput').val().trim();
    const formula = $('#crbCalcFormulaInput').val().trim();
    if (!name || !formula) { return; }
    crbCalcFields.push({ name: name, formula: formula });
    crbRenderCalcList();
    $('#crbCalcModalBackdrop').hide();
});

$('#crbGroupBySelect').on('change', crbToggleGroupBy);

$('#crbFieldSearch').on('input', function () {
    const q = $(this).val().toLowerCase();
    $('#crbFields .crb-field-chip').each(function () {
        $(this).toggle($(this).text().toLowerCase().indexOf(q) !== -1);
    });
});

$('.crb-rail-btn[data-panel]').on('click', function () {
    const target = $(this).data('panel');
    $('.crb-rail-btn[data-panel]').removeClass('active');
    $(this).addClass('active');
    $('#crbPanelData, #crbPanelFilters').hide();
    $('#' + target).show();
});

$('#crbResetBtn').on('click', function () { location.reload(); });

function crbResetCanvas() {
    $('#crbEmptyState').show();
    $('#crbChartSection, #crbTableWrap, #crbScorecard').hide();
    $('.crb-download-link').hide();
    $('#crbStatus').text('Pick a data source, tick fields, then Preview.');
}

function crbBuildParams() {
    const reportKey = $('#crbReportSelect').val();
    const params = new URLSearchParams();
    params.append('report', reportKey);

    if (CRB_MODULE_GROUPS[reportKey]) {
        $('.crb-module-cb:checked').each(function () { params.append('modules[]', $(this).val()); });
        $('.crb-field-cb:checked').each(function () { params.append('fields[]', $(this).val()); });
        $('.crb-filter-input').each(function () {
            const v = $(this).val();
            if (!v) { return; }
            const k = $(this).data('key');
            if (k === 'date_from' || k === 'date_to') { params.append(k, v); }
            else { params.append('filters[' + k + ']', v); }
        });
        return params;
    }

    $('.crb-field-cb:checked').each(function () { params.append('fields[]', $(this).val()); });
    $('.crb-filter-input').each(function () {
        const v = $(this).val();
        if (v) { params.append('filters[' + $(this).data('key') + ']', v); }
    });
    const groupBy = $('#crbGroupBySelect').val();
    if (groupBy) {
        params.append('group_by', groupBy);
    } else if (crbCalcFields.length) {
        params.append('calc_fields', JSON.stringify(crbCalcFields));
    }
    return params;
}

// Renders whatever's picked in the "Add a chart" menu against the cached
// last preview result. 2026-12-28, user-reported two issues with this:
// (1) a chart used to render ABOVE the table rather than replacing it —
// "neeye first default ah chart view kila table ah vechudura" — fixed below
// by making the view a straight either/or switch, like every real BI tool:
// picking a chart hides the table, picking Table/Pivot table shows only the
// table. (2) most menu items were disabled "Soon" stubs — enabled every one
// Chart.js can draw natively (Stacked column/bar, Combo, Scatter, Bubble,
// Radar, Ranked list); Gauge/Funnel/Treemap/Waterfall/AI summary genuinely
// need a charting plugin or an LLM call Chart.js doesn't provide, so those
// stay "Soon" rather than being faked.
// Grouped results can carry MORE than one numeric column (every ticked
// Number field becomes its own SUM column) — charts now plot all of them as
// separate series, not just the first, so ticking 2+ Number fields actually
// does something in every chart type except Pie/Donut/Scatter/Bubble (which
// are only meaningful for one series/metric).
const CRB_PALETTE = ['#ef5a5a', '#f29e8e', '#f7c6a3', '#8ecae6', '#90be6d', '#f9c74f', '#577590', '#f3722c', '#9b5de5', '#43aa8b'];

function crbRenderViz(res) {
    const $chartSection = $('#crbChartSection');
    const $scorecard = $('#crbScorecard');
    const $rankedList = $('#crbRankedList');
    const $tableWrap = $('#crbTableWrap');

    if (crbChart) { crbChart.destroy(); crbChart = null; }
    $chartSection.hide();
    $scorecard.hide();
    $rankedList.hide();
    $tableWrap.hide();

    const showsTable = (crbVizType === 'table' || crbVizType === 'pivot_table');
    const wantsChart = !showsTable;
    if (wantsChart && !res.grouped) {
        // Charts/scorecard/ranked-list are drawn from grouped (Group By /
        // "Split by") results only — without one there's nothing to plot
        // per-category, so say why instead of silently falling back with no
        // explanation.
        $('#crbStatus').text('Pick a "Split by" field above to draw a ' + crbVizType + ' view — showing the table for now.');
    }

    // 2026-12-28, user-reported (screenshot showing "Mobile"/"District"/"Zone"
    // plotted as 10-billion-scale bars in a Combined report): metricCols used
    // to be "every column except group_key", which was safe for ordinary
    // Group By results (buildCustomReportGroupedQuery() only ever returns
    // numeric SUM columns there) but wrong for module-group reports, which
    // can include string columns (Mobile, District, Zone, Active) alongside
    // numbers — those got Number()-coerced and charted as if they were
    // metrics (a phone number read as ~9.8 billion). Now filtered by the
    // column's own declared type, which custom-report-data.php now sends.
    const metricCols = res.columns.filter(function (c) { return c.key !== 'group_key' && c.type === 'number'; });
    const groupCol = res.columns.find(function (c) { return c.key === 'group_key'; });
    const canRenderAlt = wantsChart && res.grouped && res.rows.length && metricCols.length;

    if (!canRenderAlt) { $tableWrap.show(); return; }

    const top = res.rows.slice(0, 15);
    const labels = top.map(function (r) { return String(r.group_key ?? ''); });
    const metricCol = metricCols[0];

    if (crbVizType === 'scorecard') {
        const total = res.rows.reduce(function (s, r) { return s + (Number(r[metricCol.key]) || 0); }, 0);
        $scorecard.html(
            '<div class="crb-scorecard-value">' + total.toLocaleString('en-IN') + '</div>' +
            '<div class="crb-scorecard-label">' + metricCol.label + ' — total across ' + res.rows.length + (groupCol ? (' ' + groupCol.label) : '') + ' group(s)</div>'
        ).show();
        return;
    }

    if (crbVizType === 'ranked_list') {
        const maxVal = Math.max.apply(null, top.map(function (r) { return Number(r[metricCol.key]) || 0; })) || 1;
        let html = '';
        top.forEach(function (r, i) {
            const v = Number(r[metricCol.key]) || 0;
            html += '<div class="crb-ranked-row">' +
                '<div class="crb-ranked-rank">#' + (i + 1) + '</div>' +
                '<div class="crb-ranked-label" title="' + String(r.group_key ?? '') + '">' + String(r.group_key ?? '') + '</div>' +
                '<div class="crb-ranked-bar-wrap"><div class="crb-ranked-bar" style="width:' + Math.max(2, (v / maxVal) * 100) + '%"></div></div>' +
                '<div class="crb-ranked-value">' + v.toLocaleString('en-IN', { maximumFractionDigits: 2 }) + '</div>' +
                '</div>';
        });
        $rankedList.html(html).show();
        return;
    }

    // Everything below draws onto the shared <canvas> via Chart.js.
    const datasets = metricCols.map(function (col, idx) {
        return {
            label: col.label,
            data: top.map(function (r) { return Number(r[col.key]) || 0; }),
            backgroundColor: CRB_PALETTE[idx % CRB_PALETTE.length],
            borderColor: CRB_PALETTE[idx % CRB_PALETTE.length],
        };
    });

    let chartType = 'bar';
    let options = { plugins: { legend: { display: datasets.length > 1 } }, scales: { y: { beginAtZero: true } } };

    if (crbVizType === 'bar') {
        options.indexAxis = 'y';
    } else if (crbVizType === 'stacked_column') {
        options.scales = { x: { stacked: true }, y: { stacked: true, beginAtZero: true } };
    } else if (crbVizType === 'stacked_bar') {
        options.indexAxis = 'y';
        options.scales = { x: { stacked: true, beginAtZero: true }, y: { stacked: true } };
    } else if (crbVizType === 'line' || crbVizType === 'area') {
        chartType = 'line';
        datasets.forEach(function (d) { d.fill = (crbVizType === 'area'); d.tension = .2; d.backgroundColor = d.backgroundColor + '33'; });
    } else if (crbVizType === 'pie' || crbVizType === 'donut') {
        chartType = (crbVizType === 'pie') ? 'pie' : 'doughnut';
        datasets.length = 1;
        datasets[0].backgroundColor = CRB_PALETTE;
        options = { plugins: { legend: { display: true, position: 'right' } } };
    } else if (crbVizType === 'radar') {
        chartType = 'radar';
        datasets.forEach(function (d) { d.backgroundColor = d.backgroundColor + '33'; });
        options = { plugins: { legend: { display: true } } };
    } else if (crbVizType === 'combo') {
        chartType = 'bar';
        datasets.forEach(function (d, i) { if (i > 0) { d.type = 'line'; d.fill = false; } });
        options = { plugins: { legend: { display: true } }, scales: { y: { beginAtZero: true } } };
    } else if (crbVizType === 'scatter' || crbVizType === 'bubble') {
        chartType = crbVizType;
        const rCol = metricCols[1];
        datasets.length = 0;
        datasets.push({
            label: metricCol.label,
            data: top.map(function (r, i) {
                const point = { x: i, y: Number(r[metricCol.key]) || 0 };
                if (crbVizType === 'bubble') { point.r = rCol ? Math.max(4, Math.sqrt(Math.abs(Number(r[rCol.key]) || 0)) / 10) : 8; }
                return point;
            }),
            backgroundColor: CRB_PALETTE[0],
        });
        options = {
            plugins: { legend: { display: false } },
            scales: {
                x: { ticks: { callback: function (v) { return labels[v] ?? ''; } } },
                y: { beginAtZero: true },
            },
        };
    }

    $chartSection.show();
    crbChart = new Chart(document.getElementById('crbChart'), {
        type: chartType,
        data: { labels: labels, datasets: datasets },
        options: options
    });
}

$('#crbPreviewBtn').on('click', function () {
    const $btn = $(this).prop('disabled', true);
    const origHtml = $btn.html();
    $btn.html('<i class="material-icons-outlined">hourglass_empty</i> Loading…');
    $('#crbStatus').text('Loading…');
    const params = crbBuildParams();
    $.getJSON('custom-report-data.php?action=preview&' + params.toString(), function (res) {
        $btn.prop('disabled', false).html(origHtml);
        if (res.error) { $('#crbStatus').text('Error: ' + res.error); return; }

        const $head = $('#crbPreviewHead').empty();
        res.columns.forEach(function (c) { $head.append('<th>' + c.label + '</th>'); });

        const $body = $('#crbPreviewBody').empty();
        res.rows.forEach(function (row) {
            let tr = '<tr>';
            res.columns.forEach(function (c) { tr += '<td>' + (row[c.key] ?? '') + '</td>'; });
            tr += '</tr>';
            $body.append(tr);
        });

        // Totals row, 2026-12-26 user-requested: grand total under whichever
        // numeric columns are currently ticked, regardless of grouping.
        if (res.totals && Object.keys(res.totals).length) {
            let totalsTr = '<tr class="crb-totals-row">';
            res.columns.forEach(function (c, idx) {
                if (idx === 0) { totalsTr += '<td><strong>TOTAL</strong></td>'; return; }
                const v = res.totals[c.key];
                totalsTr += '<td><strong>' + (v !== undefined ? Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 }) : '') + '</strong></td>';
            });
            totalsTr += '</tr>';
            $body.append(totalsTr);
        }

        $('#crbEmptyState').hide();
        $('#crbStatus').text((res.grouped ? 'Grouped into ' : 'Showing ') + res.shown + (res.grouped ? ' groups.' : ' of ' + res.total + ' rows.'));
        $('.crb-download-link').show().attr('href', 'custom-report-data.php?action=download&' + params.toString());
        crbLastResult = res;
        crbRenderViz(res);
    }).fail(function () {
        $btn.prop('disabled', false).html(origHtml);
        $('#crbStatus').text('Could not load preview.');
    });
});

// 2026-12-26, user-reported ("click pannura ipo irukkurathu ellam kanama
// pogiduthu"): switching Report silently wipes Calculated Fields / chart
// choice with no warning, since a different report has a different field
// set. Confirm first if there's anything to lose, and revert the dropdown
// if the user backs out.
let crbPrevReportKey = $('#crbReportSelect').val();
$('#crbReportSelect').on('change', function () {
    const hasUnsavedWork = crbCalcFields.length > 0 || crbVizType !== 'table';
    if (hasUnsavedWork && !confirm('Switching reports will clear your Calculated Fields and chart settings. Continue?')) {
        $(this).val(crbPrevReportKey);
        return;
    }
    crbPrevReportKey = $(this).val();
    crbRenderFieldsAndFilters();
});
crbRenderFieldsAndFilters();
// 2026-12-28, user-reported: don't run any query automatically on page
// load ("chumma chumma intha query run aganum, nee select vechu
// kudutthutu venuna atha vechukattum") — a 2026-12-26 "default-landing
// report" feature used to auto-pick "TP Paid vs Billed (by Zone)", group
// it, and auto-click Preview on open. Removed: the page now only renders
// the Fields/Filters for whatever the Report dropdown's own first option
// is (Reset's default), and runs nothing until the admin clicks Preview.
</script>
</body>
</html>

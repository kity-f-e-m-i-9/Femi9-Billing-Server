<?php
// Company-admin counterpart of territory-partner/custom-report-data.php —
// same engine, same preview/download contract, different (company-wide,
// unscoped) report registry. See that file's own doc comment for the shared
// design; nothing here is TP-specific.
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

include("checksession.php");
require_once("include/PermissionCheck.php"); requirePermission('report');
include("config.php");
require_once __DIR__ . '/include/CustomReportDefinitions.php';
require_once __DIR__ . '/../shared/CustomReportEngine.php';

$action = $_GET['action'] ?? 'preview';

$defs       = companyCustomReportDefinitions();
$reportKey  = (string)($_GET['report'] ?? '');
$moduleGroups = companyCustomReportModuleGroups();

// Module-group reports (2026-12-28, "oru report la multiple modules" —
// user-combined, not one more fixed single-source entry) take a completely
// separate, simpler code path: no Group By / Calculated Fields (the base
// grain is already one row per entity), just a shared date range plus
// whichever modules were ticked. See buildModuleGroupQuery()'s own doc
// comment in shared/CustomReportEngine.php.
if (isset($moduleGroups[$reportKey])) {
    $group = $moduleGroups[$reportKey];
    $selectedModules = array_values(array_intersect(
        array_filter((array)($_GET['modules'] ?? []), 'is_string'),
        array_keys($group['modules'])
    ));
    $selectedFields = array_values(array_filter((array)($_GET['fields'] ?? []), 'is_string'));
    $filterValues   = array_map('strval', (array)($_GET['filters'] ?? []));
    $dateFrom = ($_GET['date_from'] ?? '') !== '' ? (string)$_GET['date_from'] : null;
    $dateTo   = ($_GET['date_to'] ?? '') !== '' ? (string)$_GET['date_to'] : null;

    [$sql, $types, $params, $fields] = buildModuleGroupQuery($group, $selectedModules, $selectedFields, $dateFrom, $dateTo, $filterValues);

    $numericExprByKey = [];
    foreach ($fields as $key => $f) {
        if ($key === 'group_key' || ($f['type'] ?? '') !== 'number') { continue; }
        $numericExprByKey[$key] = $f['expr'];
    }
    $totals = [];
    if ($numericExprByKey) {
        [$tSql, $tTypes, $tParams] = buildModuleGroupTotalsQuery($group, $selectedModules, $numericExprByKey, $dateFrom, $dateTo, $filterValues);
        $tStmt = $db_conn->prepare($tSql);
        if ($tTypes !== '') { $tStmt->bind_param($tTypes, ...$tParams); }
        $tStmt->execute();
        $totals = $tStmt->get_result()->fetch_assoc() ?: [];
        $tStmt->close();
    }

    if ($action === 'preview') {
        header('Content-Type: application/json');
        try {
            $rows = runCustomReportQuery($db_conn, $sql, $types, $params, 500);
        } catch (Throwable $e) {
            echo json_encode(['error' => 'Query failed']);
            exit;
        }
        echo json_encode([
            'columns' => array_map(fn($k, $f) => ['key' => $k, 'label' => $f['label'], 'type' => $f['type'] ?? 'string'], array_keys($fields), $fields),
            'rows'    => $rows,
            'total'   => count($rows),
            'shown'   => count($rows),
            'grouped' => true, // one row per base entity — already "grouped" at that grain, so charts work the same as a Group By result
            'totals'  => $totals,
        ]);
        exit;
    }

    if ($action === 'download') {
        $autoloadPath = __DIR__ . '/../../vendor/autoload.php';
        if (!file_exists($autoloadPath)) {
            die("Composer autoload not found: " . $autoloadPath);
        }
        require_once $autoloadPath;
        require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
        \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

        $rows = runCustomReportQuery($db_conn, $sql, $types, $params, 50000);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(sanitizeExcelSheetTitle($group['label']));

        $fieldKeys = array_keys($fields);
        $colLetters = [];
        $i = 0;
        foreach ($fieldKeys as $key) {
            $colLetters[$key] = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(++$i);
        }
        $lastCol = $colLetters[end($fieldKeys)];

        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', $group['label'] . ' — Custom Report');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF667EEA']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        foreach ($fields as $key => $f) {
            $sheet->setCellValue($colLetters[$key] . '2', $f['label']);
        }
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2563EB']],
        ]);

        $rowNum = 3;
        foreach ($rows as $row) {
            foreach ($fields as $key => $f) {
                $sheet->setCellValue($colLetters[$key] . $rowNum, $row[$key] ?? '');
            }
            $rowNum++;
        }

        if ($totals) {
            $firstKey = array_key_first($fields);
            $sheet->setCellValue($colLetters[$firstKey] . $rowNum, 'TOTAL');
            foreach ($totals as $key => $value) {
                if (!isset($colLetters[$key])) { continue; }
                $sheet->setCellValue($colLetters[$key] . $rowNum, $value);
            }
            $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFEFF2F7']],
            ]);
            $rowNum++;
        }

        foreach ($colLetters as $letter) {
            $sheet->getColumnDimension($letter)->setWidth(18);
        }
        $sheet->setAutoFilter("A2:{$lastCol}2");
        $sheet->freezePane('A3');

        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $reportKey . '-custom-report-' . date('Y-m-d') . '.xlsx"');
        header('Cache-Control: max-age=0');
        $writer = new XlsxWriter($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action']);
    exit;
}

if (!isset($defs[$reportKey])) {
    http_response_code(400);
    echo json_encode(['error' => 'Unknown report']);
    exit;
}
$def = $defs[$reportKey];

$selectedFields = array_values(array_filter((array)($_GET['fields'] ?? []), 'is_string'));
$filterValues   = array_map('strval', (array)($_GET['filters'] ?? []));
$scopeParams    = []; // Company sees every TP/shop — no own-id scope to bind.

// Group By (pivot-lite) takes over the whole query shape — see
// buildCustomReportGroupedQuery()'s own doc comment for why calculated
// fields are not combined with it.
$groupBy = (string)($_GET['group_by'] ?? '');
$isGrouped = $groupBy !== '' && isset($def['fields'][$groupBy]) && ($def['fields'][$groupBy]['type'] ?? '') === 'string';
$extraFields = []; // populated below only in the ungrouped/calculated-fields branch

if ($isGrouped) {
    $numericSelected = array_values(array_filter($selectedFields, fn($k) => ($def['fields'][$k]['type'] ?? '') === 'number'));
    [$sql, $types, $params, $fields] = buildCustomReportGroupedQuery($def, $groupBy, $numericSelected, $filterValues, $scopeParams);
} else {
    // Calculated fields: each {name, formula} is compiled against this
    // report's own numeric fields only (see compileCustomReportFormula()) —
    // an invalid/unrecognised formula is silently dropped, not an error,
    // since a user mid-typing a formula shouldn't break the preview.
    $calcFieldsRaw = json_decode((string)($_GET['calc_fields'] ?? '[]'), true) ?: [];
    $numericExprByKey = [];
    foreach ($def['fields'] as $k => $f) {
        if (($f['type'] ?? '') === 'number') { $numericExprByKey[$k] = $f['expr']; }
    }
    $extraFields = [];
    $calcIndex = 0;
    foreach ((array)$calcFieldsRaw as $cf) {
        $name    = trim((string)($cf['name'] ?? ''));
        $formula = (string)($cf['formula'] ?? '');
        if ($name === '' || $formula === '') { continue; }
        $compiled = compileCustomReportFormula($numericExprByKey, $formula);
        if ($compiled === null) { continue; }
        $extraFields['calc_' . $calcIndex++] = ['label' => $name, 'sql' => $compiled, 'type' => 'number'];
    }
    [$sql, $types, $params, $fields] = buildCustomReportQuery($def, $selectedFields, $filterValues, $scopeParams, $extraFields);
}

// Totals row (2026-12-26, user-requested): sum every numeric column
// currently on screen, grand-total across all matching rows regardless of
// Group By. Built from the same field/extraField expressions already used
// above, so it can never show a total for a column that isn't displayed.
$numericExprByKey = [];
foreach ($fields as $key => $f) {
    if (($f['type'] ?? '') !== 'number') { continue; }
    if ($key === 'row_count') { $numericExprByKey[$key] = '1'; }
    elseif (isset($def['fields'][$key]['expr'])) { $numericExprByKey[$key] = $def['fields'][$key]['expr']; }
    elseif (isset($extraFields[$key]['sql'])) { $numericExprByKey[$key] = $extraFields[$key]['sql']; }
}
$totals = [];
if ($numericExprByKey) {
    [$tSql, $tTypes, $tParams] = buildCustomReportTotalsQuery($def, $numericExprByKey, $filterValues, $scopeParams);
    $tStmt = $db_conn->prepare($tSql);
    if ($tTypes !== '') { $tStmt->bind_param($tTypes, ...$tParams); }
    $tStmt->execute();
    $totals = $tStmt->get_result()->fetch_assoc() ?: [];
    $tStmt->close();
}

if ($action === 'preview') {
    header('Content-Type: application/json');
    try {
        $rows = runCustomReportQuery($db_conn, $sql, $types, $params, $isGrouped ? 500 : 100);
    } catch (Throwable $e) {
        echo json_encode(['error' => 'Query failed']);
        exit;
    }

    if ($isGrouped) {
        $totalCount = count($rows); // grouped result sets are naturally small — no separate count query needed
    } else {
        // 2026-12-26, real bug found via user report (DM Get Order Conversion
        // preview silently failed): this used to grab the WHERE clause by
        // naively exploding the already-built $sql on the literal text
        // " WHERE " — which breaks the moment any selected field's own expr
        // contains a correlated subquery with its own WHERE (e.g.
        // dm_get_order_conversion's is_converted field), since explode()
        // then grabs that inner WHERE instead of the real outer one,
        // producing garbage SQL. Building the WHERE independently via
        // buildCustomReportWhere() (the same function the main query itself
        // uses) can never have this problem.
        [$countWhereSql, $countTypes, $countParams] = buildCustomReportWhere($def, $filterValues, $scopeParams);
        $countSql  = 'SELECT COUNT(*) AS c FROM ' . $def['base_from'] . ' WHERE ' . $countWhereSql;
        $countStmt = $db_conn->prepare($countSql);
        if ($countTypes !== '') { $countStmt->bind_param($countTypes, ...$countParams); }
        $countStmt->execute();
        $totalCount = (int)($countStmt->get_result()->fetch_assoc()['c'] ?? count($rows));
        $countStmt->close();
    }

    echo json_encode([
        'columns' => array_map(fn($k, $f) => ['key' => $k, 'label' => $f['label'], 'type' => $f['type'] ?? 'string'], array_keys($fields), $fields),
        'rows'    => $rows,
        'total'   => $totalCount,
        'shown'   => count($rows),
        'grouped' => $isGrouped,
        'totals'  => $totals,
    ]);
    exit;
}

if ($action === 'download') {
    $autoloadPath = __DIR__ . '/../../vendor/autoload.php';
    if (!file_exists($autoloadPath)) {
        die("Composer autoload not found: " . $autoloadPath);
    }
    require_once $autoloadPath;
    require_once __DIR__ . '/../shared/SafeSpreadsheetBinder.php';
    \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new FemiSafeValueBinder());

    $rows = runCustomReportQuery($db_conn, $sql, $types, $params, 50000);

    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle(sanitizeExcelSheetTitle($def['label']));

    $fieldKeys = array_keys($fields);
    $colLetters = [];
    $i = 0;
    foreach ($fieldKeys as $key) {
        $colLetters[$key] = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(++$i);
    }
    $lastCol = $colLetters[end($fieldKeys)];

    $sheet->mergeCells("A1:{$lastCol}1");
    $sheet->setCellValue('A1', $def['label'] . ' — Custom Report');
    $sheet->getStyle('A1')->applyFromArray([
        'font' => ['bold' => true, 'size' => 12, 'color' => ['argb' => 'FFFFFFFF']],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF667EEA']],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
    ]);
    $sheet->getRowDimension(1)->setRowHeight(26);

    foreach ($fields as $key => $f) {
        $sheet->setCellValue($colLetters[$key] . '2', $f['label']);
    }
    $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
        'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF2563EB']],
    ]);

    $rowNum = 3;
    foreach ($rows as $row) {
        foreach ($fields as $key => $f) {
            $sheet->setCellValue($colLetters[$key] . $rowNum, $row[$key] ?? '');
        }
        $rowNum++;
    }

    // Totals row, 2026-12-26 user-requested: same grand totals shown on the
    // preview screen, appended under the data so a download always matches
    // what was just previewed.
    if ($totals) {
        $firstKey = array_key_first($fields);
        $sheet->setCellValue($colLetters[$firstKey] . $rowNum, 'TOTAL');
        foreach ($totals as $key => $value) {
            if (!isset($colLetters[$key])) { continue; }
            $sheet->setCellValue($colLetters[$key] . $rowNum, $value);
        }
        $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFEFF2F7']],
        ]);
        $rowNum++;
    }

    foreach ($colLetters as $letter) {
        $sheet->getColumnDimension($letter)->setWidth(18);
    }
    $sheet->setAutoFilter("A2:{$lastCol}2");
    $sheet->freezePane('A3');

    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="' . $reportKey . '-custom-report-' . date('Y-m-d') . '.xlsx"');
    header('Cache-Control: max-age=0');
    $writer = new XlsxWriter($spreadsheet);
    $writer->save('php://output');
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Unknown action']);

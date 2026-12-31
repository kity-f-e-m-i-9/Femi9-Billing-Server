<?php
// Generic engine behind every "Custom Report" builder page (TP's first,
// others to follow with their own *CustomReportDefinitions.php registry —
// see territory-partner/include/CustomReportDefinitions.php for the field/
// filter shape this expects). Given one report definition plus the fields
// and filter values a user picked in the browser, builds a single
// parameterised SELECT — every column and filter comes from the whitelist
// in the definition array, never from raw request input, so a user can only
// ever select combinations the definition's author already approved.
declare(strict_types=1);

/** Shared by both query builders below: every filter's SQL/param comes straight from the definition's own whitelist. */
function buildCustomReportWhere(array $def, array $filterValues, array $scopeParams): array
{
    $where  = [$def['scope_where']];
    $types  = $def['scope_types'];
    $params = $scopeParams;

    foreach ($def['filters'] as $key => $fdef) {
        $val = $filterValues[$key] ?? '';
        if ($val === '' || $val === null) {
            continue;
        }
        $where[]  = $fdef['sql'];
        $types   .= $fdef['param_type'];
        $params[] = !empty($fdef['like']) ? '%' . $val . '%' : $val;
    }

    return [implode(' AND ', $where), $types, $params];
}

/**
 * @param array $def            One entry from a *CustomReportDefinitions() registry.
 * @param array $selectedFields Field keys the user checked; unknown keys are dropped silently.
 * @param array $filterValues   [filter key => submitted value]; empty/missing values are skipped.
 * @param array $scopeParams    Bound ahead of any filter params, matching $def['scope_types'].
 * @param array $extraFields    [key => ['label'=>string,'sql'=>string,'type'=>string]] — pre-compiled
 *                               calculated-field SQL (see compileCustomReportFormula()), appended after
 *                               the whitelisted fields. The caller is responsible for having validated
 *                               'sql' — this function trusts it as-is.
 * @return array{0:string,1:string,2:array,3:array} [$sql, $paramTypes, $params, $selectedFieldDefs]
 */
function buildCustomReportQuery(array $def, array $selectedFields, array $filterValues, array $scopeParams, array $extraFields = []): array
{
    $fields = [];
    foreach ($selectedFields as $key) {
        if (isset($def['fields'][$key])) {
            $fields[$key] = $def['fields'][$key];
        }
    }
    if (!$fields) {
        $fields = $def['fields'];
    }

    $selectParts = [];
    foreach ($fields as $key => $f) {
        $selectParts[] = $f['expr'] . ' AS `' . $key . '`';
    }
    foreach ($extraFields as $key => $f) {
        $selectParts[] = $f['sql'] . ' AS `' . $key . '`';
        $fields[$key]  = ['label' => $f['label'], 'type' => $f['type'] ?? 'number'];
    }

    [$whereSql, $types, $params] = buildCustomReportWhere($def, $filterValues, $scopeParams);

    $sql = 'SELECT ' . implode(', ', $selectParts)
         . ' FROM ' . $def['base_from']
         . ' WHERE ' . $whereSql
         . ' ORDER BY ' . $def['default_order'];

    return [$sql, $types, $params, $fields];
}

/**
 * Pivot-lite: one string-type field to group by, SUM() over every selected
 * numeric field, plus an always-present row count. Calculated fields are
 * deliberately not supported here (SUM of a formula needs the formula summed
 * per-component, not evaluated then summed — out of scope for now; the UI
 * disables calculated fields while a Group By is active).
 */
function buildCustomReportGroupedQuery(array $def, string $groupByKey, array $numericFieldKeys, array $filterValues, array $scopeParams): array
{
    if (!isset($def['fields'][$groupByKey]) || ($def['fields'][$groupByKey]['type'] ?? '') !== 'string') {
        throw new InvalidArgumentException('Invalid group-by field');
    }
    $groupExpr  = $def['fields'][$groupByKey]['expr'];
    $groupLabel = $def['fields'][$groupByKey]['label'];

    $selectParts = [$groupExpr . ' AS `group_key`'];
    $fields = ['group_key' => ['label' => $groupLabel, 'type' => 'string']];

    foreach ($numericFieldKeys as $key) {
        if (!isset($def['fields'][$key]) || ($def['fields'][$key]['type'] ?? '') !== 'number') {
            continue;
        }
        $selectParts[] = 'SUM(' . $def['fields'][$key]['expr'] . ') AS `' . $key . '`';
        $fields[$key]  = ['label' => $def['fields'][$key]['label'], 'type' => 'number'];
    }
    $selectParts[] = 'COUNT(*) AS `row_count`';
    $fields['row_count'] = ['label' => 'Row Count', 'type' => 'number'];

    [$whereSql, $types, $params] = buildCustomReportWhere($def, $filterValues, $scopeParams);

    $sql = 'SELECT ' . implode(', ', $selectParts)
         . ' FROM ' . $def['base_from']
         . ' WHERE ' . $whereSql
         . ' GROUP BY (' . $groupExpr . ')'
         . ' ORDER BY row_count DESC';

    return [$sql, $types, $params, $fields];
}

/**
 * Grand-total row for the Totals footer, 2026-12-26 user-requested: whatever
 * numeric columns are currently on screen, sum them across every matching
 * row — regardless of Group By, since a grouped table's own per-group sums
 * still need a bottom-line total across all groups. $numericExprByKey must
 * be [outputKey => raw SQL expr] for every number-type column currently
 * selected (ordinary fields and calculated fields alike); callers build it
 * from the same field/extraField definitions already used for the main
 * query, so the totals row can never show a column that isn't actually
 * displayed. Returns ['', '', [], []] (no totals) when there are no numeric
 * columns to sum.
 */
function buildCustomReportTotalsQuery(array $def, array $numericExprByKey, array $filterValues, array $scopeParams): array
{
    if (!$numericExprByKey) {
        return ['', '', [], []];
    }
    $selectParts = [];
    foreach ($numericExprByKey as $key => $expr) {
        $selectParts[] = 'SUM(' . $expr . ') AS `' . $key . '`';
    }
    [$whereSql, $types, $params] = buildCustomReportWhere($def, $filterValues, $scopeParams);
    $sql = 'SELECT ' . implode(', ', $selectParts) . ' FROM ' . $def['base_from'] . ' WHERE ' . $whereSql;
    return [$sql, $types, $params, array_keys($numericExprByKey)];
}

/**
 * Compiles a user-typed formula (e.g. "total - discount") into a SQL
 * fragment, strictly as a defence against SQL injection: the formula is
 * tokenized into identifiers/numbers/operators/parens, and every identifier
 * token must match, verbatim, a key in $fieldExprByKey (the current report's
 * own whitelisted numeric fields) — any other character or unknown
 * identifier anywhere in the string causes this to return null (reject)
 * rather than silently dropping the bad part. Numbers/operators/parens pass
 * through unchanged since that charset alone cannot carry SQL.
 */
function compileCustomReportFormula(array $fieldExprByKey, string $formula): ?string
{
    $trimmed = trim($formula);
    if ($trimmed === '' || strlen($trimmed) > 200) {
        return null;
    }
    if (!preg_match_all('/\s+|[A-Za-z_][A-Za-z0-9_]*|\d+\.?\d*|[+\-*\/()]/', $trimmed, $m)) {
        return null;
    }
    $reconstructed = implode('', $m[0]);
    if ($reconstructed !== $trimmed) {
        return null; // a character outside the tokenizer's charset slipped through
    }

    $sql = '';
    foreach ($m[0] as $tok) {
        if (trim($tok) === '') {
            $sql .= ' ';
            continue;
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tok)) {
            if (!isset($fieldExprByKey[$tok])) {
                return null; // identifier not in the current report's whitelist
            }
            $sql .= '(' . $fieldExprByKey[$tok] . ')';
        } else {
            $sql .= $tok; // digit/operator/paren — safe as-is
        }
    }
    return $sql;
}

/** Runs the query built above and returns plain associative rows, capped at $limit (0 = no cap). */
function runCustomReportQuery(mysqli $db, string $sql, string $types, array $params, int $limit = 0): array
{
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Query prepare failed: ' . $db->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Module-group reports (2026-12-28, user-requested: "enakku irukkura datas
 * ellam vechu customized ahh ready pannura matthiri" — real cross-module
 * combination, picked by the user themselves, not one more fixed single-
 * source report). A module group has ONE base entity (e.g. one row per
 * Territory Partner) plus any number of optional "modules" the user ticks on
 * (e.g. Paid vs Billed, Shop Invoices, DM Orders) — each module contributes
 * fields via its own pre-aggregated LEFT JOIN subquery keyed to the base
 * entity's id, so joining several 1:many child tables never explodes the row
 * count (a TP always stays exactly one row, however many modules are added).
 *
 * Definition shape (see company/include/CustomReportDefinitions.php's
 * companyCustomReportModuleGroups() for a worked example):
 *   [
 *     'label'         => string,
 *     'base_from'     => string (FROM clause for the base entity alone),
 *     'base_where'    => string (always-applied WHERE, no params),
 *     'default_order' => string,
 *     'label_field'   => string (SQL expr selected as `group_key` — the row's
 *                         own display name, always present, never a pickable field),
 *     'base_fields'   => [key => ['label'=>, 'expr'=>, 'type'=>]] (always joinable, no module needed),
 *     'filters'       => same shape as a normal report definition's 'filters',
 *     'modules' => [
 *       moduleKey => [
 *         'label'      => string,
 *         'date_pairs' => int (how many COALESCE(?,...)/COALESCE(?,...) pairs the 'join' SQL embeds,
 *                          i.e. how many [date_from, date_to] param pairs to bind for this module,
 *                          in the order they appear in 'join'),
 *         'join'       => string (LEFT JOIN ... subquery, '?' placeholders in date-pair order),
 *         'fields'     => [key => ['label'=>, 'expr'=>, 'type'=>]],
 *       ],
 *     ],
 *   ]
 *
 * A single shared date range (one $dateFrom/$dateTo, not per-module) is
 * embedded into every module's own join via COALESCE(?, '1900-01-01')/
 * COALESCE(?, '2999-12-31') so the SQL text's shape never changes whether or
 * not the user filled in the date filter — only the bound values do.
 *
 * @return array{0:string,1:string,2:array,3:array} [$sql, $types, $params, $allFieldsIncludingSelected]
 */
function buildModuleGroupQuery(array $group, array $selectedModuleKeys, array $selectedFieldKeys, ?string $dateFrom, ?string $dateTo, array $filterValues): array
{
    $allFields = $group['base_fields'];
    foreach ($selectedModuleKeys as $mk) {
        if (!isset($group['modules'][$mk])) {
            continue;
        }
        foreach ($group['modules'][$mk]['fields'] as $fk => $f) {
            $allFields[$fk] = $f;
        }
    }

    $wantedKeys  = $selectedFieldKeys ? array_values(array_intersect($selectedFieldKeys, array_keys($allFields))) : array_keys($allFields);
    $selectParts = [$group['label_field'] . ' AS `group_key`'];
    foreach ($wantedKeys as $key) {
        $selectParts[] = $allFields[$key]['expr'] . ' AS `' . $key . '`';
    }

    $sql   = 'SELECT ' . implode(', ', $selectParts) . ' FROM ' . $group['base_from'];
    $types = '';
    $params = [];

    foreach ($selectedModuleKeys as $mk) {
        if (!isset($group['modules'][$mk])) {
            continue;
        }
        $mod = $group['modules'][$mk];
        $sql .= ' ' . $mod['join'];
        for ($i = 0, $n = $mod['date_pairs'] ?? 0; $i < $n; $i++) {
            $types   .= 'ss';
            $params[] = $dateFrom;
            $params[] = $dateTo;
        }
    }

    $where = [$group['base_where'] ?? '1=1'];
    foreach ($group['filters'] ?? [] as $fk => $fdef) {
        $val = $filterValues[$fk] ?? '';
        if ($val === '' || $val === null) {
            continue;
        }
        $where[]  = $fdef['sql'];
        $types   .= $fdef['param_type'];
        $params[] = !empty($fdef['like']) ? '%' . $val . '%' : $val;
    }
    $sql .= ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . ($group['default_order'] ?? '1');

    $outFields = ['group_key' => ['label' => $group['label'] ?? 'Name', 'type' => 'string']];
    foreach ($wantedKeys as $key) {
        $outFields[$key] = $allFields[$key];
    }

    return [$sql, $types, $params, $outFields];
}

/** Same join/filter shape as buildModuleGroupQuery(), summed instead of selected per-row — the module-group Totals row. */
function buildModuleGroupTotalsQuery(array $group, array $selectedModuleKeys, array $numericExprByKey, ?string $dateFrom, ?string $dateTo, array $filterValues): array
{
    if (!$numericExprByKey) {
        return ['', '', []];
    }
    $selectParts = [];
    foreach ($numericExprByKey as $key => $expr) {
        $selectParts[] = 'SUM(' . $expr . ') AS `' . $key . '`';
    }
    $sql = 'SELECT ' . implode(', ', $selectParts) . ' FROM ' . $group['base_from'];
    $types = '';
    $params = [];

    foreach ($selectedModuleKeys as $mk) {
        if (!isset($group['modules'][$mk])) {
            continue;
        }
        $mod = $group['modules'][$mk];
        $sql .= ' ' . $mod['join'];
        for ($i = 0, $n = $mod['date_pairs'] ?? 0; $i < $n; $i++) {
            $types   .= 'ss';
            $params[] = $dateFrom;
            $params[] = $dateTo;
        }
    }

    $where = [$group['base_where'] ?? '1=1'];
    foreach ($group['filters'] ?? [] as $fk => $fdef) {
        $val = $filterValues[$fk] ?? '';
        if ($val === '' || $val === null) {
            continue;
        }
        $where[]  = $fdef['sql'];
        $types   .= $fdef['param_type'];
        $params[] = !empty($fdef['like']) ? '%' . $val . '%' : $val;
    }
    $sql .= ' WHERE ' . implode(' AND ', $where);

    return [$sql, $types, $params];
}

/**
 * A report's own `label` is written as a free-text display string (used as
 * both the xlsx title-row text and, until now, the sheet tab name) — Excel
 * sheet tab names reject `/ \ : ? * [ ]` and cap out at 31 chars, so a label
 * like "DM Orders (Get Order / No Order)" throws if passed to setTitle()
 * unchanged. Only the sheet tab uses this; cell A1's own title text still
 * gets the full, unmodified label.
 */
function sanitizeExcelSheetTitle(string $label): string
{
    $clean = str_replace(['/', '\\', ':', '?', '*', '[', ']'], '-', $label);
    return substr($clean, 0, 31);
}

<?php
// Data-source registry for the Company "Custom Report" builder
// (custom-report.php / custom-report-data.php) — the company-admin
// counterpart of territory-partner/include/CustomReportDefinitions.php.
// Same whitelist-only shape (see shared/CustomReportEngine.php's doc
// comment): a user can only ever select a field/filter key already listed
// here, never a raw column name. Unlike the TP version, Company sees across
// every TP (no from_user_id scope restriction), so scope_where/scope_types/
// scope_params are effectively empty here — add a real WHERE scope only if
// a future report genuinely needs one (e.g. one entity/company_godown only).
function companyCustomReportDefinitions(): array {
    return [
        'shop_invoices' => [
            'label' => 'TP Shop Invoices (All TPs)',
            'base_from' => "user_invoice ui
                LEFT JOIN shop s ON s.temp_id = ui.to_user_id
                LEFT JOIN partner_location_nodes dn ON dn.id = s.district_id
                LEFT JOIN territory_partners tp ON tp.id = ui.from_user_id",
            'scope_where' => "ui.from_user_type = 'territory_partner' AND ui.to_user_type = 'shop'",
            'scope_types' => '',
            'default_order' => 'ui.date DESC, ui.id DESC',
            'fields' => [
                'tp_name'     => ['label' => 'Territory Partner', 'expr' => "COALESCE(tp.name, 'Na')", 'type' => 'string'],
                'inv_number'  => ['label' => 'Invoice Number',    'expr' => 'ui.inv_number',          'type' => 'string'],
                'inv_date'    => ['label' => 'Invoice Date',      'expr' => 'ui.date',                'type' => 'date'],
                'shop_name'   => ['label' => 'Shop Name',         'expr' => 's.name',                 'type' => 'string'],
                'shop_mobile' => ['label' => 'Shop Mobile',       'expr' => 's.mobile_number',         'type' => 'string'],
                'district'    => ['label' => 'District',          'expr' => "COALESCE(dn.name, 'Na')", 'type' => 'string'],
                'sub_total'   => ['label' => 'Sub Total',         'expr' => 'ui.sub_total',            'type' => 'number'],
                'discount'    => ['label' => 'Discount',          'expr' => 'ui.discount',             'type' => 'number'],
                'total'       => ['label' => 'Total Amount',      'expr' => 'ui.total',                'type' => 'number'],
                'status'      => ['label' => 'Status',            'expr' => 'ui.status',               'type' => 'string'],
                'gst_type'    => ['label' => 'GST Type',          'expr' => 'ui.gst_type',             'type' => 'string'],
                'credit'      => ['label' => 'Credit (Days)',     'expr' => 'ui.credit',               'type' => 'number'],
            ],
            'filters' => [
                'date_from' => ['label' => 'From Date', 'type' => 'date', 'sql' => 'ui.date >= ?', 'param_type' => 's'],
                'date_to'   => ['label' => 'To Date',   'type' => 'date', 'sql' => 'ui.date <= ?', 'param_type' => 's'],
                'tp_id'     => ['label' => 'Territory Partner', 'type' => 'tp_select', 'sql' => 'ui.from_user_id = ?', 'param_type' => 's'],
                'district'  => ['label' => 'District',  'type' => 'district_select', 'sql' => 's.district_id = ?', 'param_type' => 'i'],
                'status'    => ['label' => 'Status',    'type' => 'select', 'sql' => 'ui.status = ?', 'param_type' => 's',
                                'options' => ['draft' => 'Draft', 'submitted' => 'Submitted', 'cancelled' => 'Cancelled']],
                'shop_name' => ['label' => 'Shop Name contains', 'type' => 'text', 'sql' => 's.name LIKE ?', 'param_type' => 's', 'like' => true],
            ],
        ],
        'territory_partners' => [
            'label' => 'Territory Partners (Master List)',
            'base_from' => "territory_partners tp",
            'scope_where' => "tp.deleted_at IS NULL",
            'scope_types' => '',
            'default_order' => 'tp.name ASC',
            'fields' => [
                'tp_id'       => ['label' => 'TP ID',             'expr' => 'tp.tp_id',             'type' => 'string'],
                'name'        => ['label' => 'Name',              'expr' => 'tp.name',              'type' => 'string'],
                'company_name'=> ['label' => 'Company Name',      'expr' => 'tp.company_name',      'type' => 'string'],
                'mobile'      => ['label' => 'Mobile',            'expr' => 'tp.mobile',             'type' => 'string'],
                'email'       => ['label' => 'Email',             'expr' => 'tp.email',              'type' => 'string'],
                'assigned_district' => ['label' => 'Assigned District', 'expr' => 'tp.assigned_district', 'type' => 'string'],
                'is_active'   => ['label' => 'Active',            'expr' => "IF(tp.is_active=1,'Yes','No')", 'type' => 'string'],
                'stock_initialized' => ['label' => 'Stock Initialized', 'expr' => "IF(tp.stock_initialized=1,'Yes','No')", 'type' => 'string'],
                'created_at'  => ['label' => 'Created At',        'expr' => 'tp.created_at',         'type' => 'date'],
                'last_login'  => ['label' => 'Last Login',        'expr' => 'tp.last_login',         'type' => 'date'],
            ],
            'filters' => [
                'is_active' => ['label' => 'Active Only', 'type' => 'select', 'sql' => 'tp.is_active = ?', 'param_type' => 'i',
                                 'options' => ['1' => 'Active', '0' => 'Inactive']],
                'district'  => ['label' => 'Assigned District contains', 'type' => 'text', 'sql' => 'tp.assigned_district LIKE ?', 'param_type' => 's', 'like' => true],
                'name'      => ['label' => 'Name contains', 'type' => 'text', 'sql' => 'tp.name LIKE ?', 'param_type' => 's', 'like' => true],
            ],
        ],
        'sales_bdm' => [
            'label' => 'Sales BDM (Master List)',
            'base_from' => "sales_bdm_staff b
                LEFT JOIN salesbdm_team_levels lvl ON lvl.id = b.team_level_id
                LEFT JOIN sales_bdm_staff mgr ON mgr.id = b.manager_id",
            'scope_where' => "b.deleted_at IS NULL",
            'scope_types' => '',
            'default_order' => 'b.bdm_name ASC',
            'fields' => [
                'bdm_name'     => ['label' => 'Name',           'expr' => 'b.bdm_name',                   'type' => 'string'],
                'bdm_mobile'   => ['label' => 'Mobile',         'expr' => 'b.bdm_mobile',                  'type' => 'string'],
                'bdm_email'    => ['label' => 'Email',          'expr' => 'b.bdm_email',                   'type' => 'string'],
                'zone'         => ['label' => 'Zone',           'expr' => 'b.zone',                        'type' => 'string'],
                'level'        => ['label' => 'Level',          'expr' => "COALESCE(lvl.level_name, 'Na')", 'type' => 'string'],
                'manager_name' => ['label' => 'Reports To',     'expr' => "COALESCE(mgr.bdm_name, 'Na')",  'type' => 'string'],
                'account_status' => ['label' => 'Account Status', 'expr' => 'b.account_status',            'type' => 'string'],
                'monthly_target' => ['label' => 'Monthly Target', 'expr' => 'b.monthly_target_amount',     'type' => 'number'],
                'last_login'   => ['label' => 'Last Login',     'expr' => 'b.last_login',                  'type' => 'date'],
                'created_at'   => ['label' => 'Created At',     'expr' => 'b.created_at',                  'type' => 'date'],
            ],
            'filters' => [
                'account_status' => ['label' => 'Account Status', 'type' => 'select', 'sql' => 'b.account_status = ?', 'param_type' => 's',
                                      'options' => ['active' => 'Active', 'inactive' => 'Inactive']],
                'zone'  => ['label' => 'Zone contains', 'type' => 'text', 'sql' => 'b.zone LIKE ?', 'param_type' => 's', 'like' => true],
                'name'  => ['label' => 'Name contains', 'type' => 'text', 'sql' => 'b.bdm_name LIKE ?', 'param_type' => 's', 'like' => true],
            ],
        ],
        'marketing_staff' => [
            'label' => 'Marketing Staff (SM/ASM/DM)',
            'base_from' => "marketing_staff m
                LEFT JOIN marketing_team_levels lvl ON lvl.id = m.team_level_id
                LEFT JOIN marketing_staff mgr ON mgr.id = m.manager_id",
            'scope_where' => "m.deleted_at IS NULL",
            'scope_types' => '',
            'default_order' => 'm.ms_name ASC',
            'fields' => [
                'ms_name'      => ['label' => 'Name',           'expr' => 'm.ms_name',                     'type' => 'string'],
                'ms_mobile'    => ['label' => 'Mobile',         'expr' => 'm.ms_mobile',                   'type' => 'string'],
                'ms_email'     => ['label' => 'Email',          'expr' => 'm.ms_email',                    'type' => 'string'],
                'level'        => ['label' => 'Level',          'expr' => "COALESCE(lvl.level_name, 'Na')", 'type' => 'string'],
                'manager_name' => ['label' => 'Reports To',     'expr' => "COALESCE(mgr.ms_name, 'Na')",   'type' => 'string'],
                'account_status' => ['label' => 'Account Status', 'expr' => 'm.account_status',            'type' => 'string'],
                'monthly_target' => ['label' => 'Monthly Target', 'expr' => 'm.monthly_target_amount',     'type' => 'number'],
                'last_login'   => ['label' => 'Last Login',     'expr' => 'm.last_login',                  'type' => 'date'],
            ],
            'filters' => [
                'account_status' => ['label' => 'Account Status', 'type' => 'select', 'sql' => 'm.account_status = ?', 'param_type' => 's',
                                      'options' => ['active' => 'Active', 'inactive' => 'Inactive']],
                'level' => ['label' => 'Level contains', 'type' => 'text', 'sql' => 'lvl.level_name LIKE ?', 'param_type' => 's', 'like' => true],
                'name'  => ['label' => 'Name contains', 'type' => 'text', 'sql' => 'm.ms_name LIKE ?', 'param_type' => 's', 'like' => true],
            ],
        ],
        'dm_orders' => [
            'label' => 'DM Orders (Get Order / No Order)',
            'base_from' => "ms_orders o
                LEFT JOIN marketing_staff m ON m.id = o.ms_id
                LEFT JOIN shop s ON s.id = o.shop_id
                LEFT JOIN partner_location_nodes dn ON dn.id = s.district_id
                LEFT JOIN territory_partners tp ON tp.id = o.tp_id
                LEFT JOIN products p ON p.id = o.pr_id",
            'scope_where' => '1=1',
            'scope_types' => '',
            'default_order' => 'o.order_date DESC, o.id DESC',
            'fields' => [
                'order_date'  => ['label' => 'Order Date',       'expr' => 'o.order_date',                  'type' => 'date'],
                'dm_name'     => ['label' => 'DM Name',          'expr' => "COALESCE(m.ms_name, 'Na')",     'type' => 'string'],
                'shop_name'   => ['label' => 'Shop Name',        'expr' => "COALESCE(s.name, 'Na')",        'type' => 'string'],
                'district'    => ['label' => 'District',         'expr' => "COALESCE(dn.name, 'Na')",       'type' => 'string'],
                'tp_name'     => ['label' => 'TP Assigned',      'expr' => "COALESCE(tp.name, 'Not Assigned')", 'type' => 'string'],
                // 2026-12-26, audit fix: o.order_category is ONLY populated on
                // No-Order visits — every real Get Order row (84,631 of them)
                // has it blank, so the raw column silently hid all Get Order
                // rows from this field/filter. Category for a Get Order row
                // comes from the ordered product's own products.category
                // instead (same schema quirk + fix as dm_get_order_conversion).
                'order_category' => ['label' => 'Category', 'expr' =>
                    "(CASE WHEN o.new_order='yes' AND p.category='napkin' THEN 'napkin'
                           WHEN o.new_order='yes' AND p.category='diaper' THEN 'diaper'
                           WHEN o.new_order<>'yes' AND o.order_category<>'' THEN o.order_category
                           ELSE 'Na' END)", 'type' => 'string'],
                'new_order'   => ['label' => 'Order Placed?',    'expr' => "IF(o.new_order='yes','Yes','No')", 'type' => 'string'],
                'noorder_reason' => ['label' => 'No-Order Reason', 'expr' => 'o.noorder_reason',             'type' => 'string'],
                'qty'         => ['label' => 'Quantity',         'expr' => 'o.qty',                         'type' => 'number'],
            ],
            'filters' => [
                'date_from' => ['label' => 'From Date', 'type' => 'date', 'sql' => 'o.order_date >= ?', 'param_type' => 's'],
                'date_to'   => ['label' => 'To Date',   'type' => 'date', 'sql' => 'o.order_date <= ?', 'param_type' => 's'],
                'ms_id'     => ['label' => 'DM', 'type' => 'ms_select', 'sql' => 'o.ms_id = ?', 'param_type' => 'i'],
                'district'  => ['label' => 'District',  'type' => 'district_select', 'sql' => 's.district_id = ?', 'param_type' => 'i'],
                'order_category' => ['label' => 'Category', 'type' => 'select', 'sql' =>
                    "(CASE WHEN o.new_order='yes' AND p.category='napkin' THEN 'napkin'
                           WHEN o.new_order='yes' AND p.category='diaper' THEN 'diaper'
                           WHEN o.new_order<>'yes' AND o.order_category<>'' THEN o.order_category
                           ELSE 'Na' END) = ?", 'param_type' => 's',
                                      'options' => ['napkin' => 'Napkin', 'diaper' => 'Diaper']],
                'new_order' => ['label' => 'Order Placed?', 'type' => 'select', 'sql' => "o.new_order = ?", 'param_type' => 's',
                                 'options' => ['yes' => 'Yes (Get Order)', 'no' => 'No Order']],
            ],
        ],
        'tp_paid_vs_billed' => [
            // 2026-12-26, user-requested: mirrors tp-paid-vs-billed-by-zone.php's
            // own Paid (tp_advance_payments)/Billed (tp_invoices)/Balance figures,
            // as a reusable Custom Report source. One row per payment or per
            // invoice (UNION ALL), so the existing generic "Group By" feature
            // (SUM per group) does the same per-TP rollup that page computes with
            // 3 separate per-TP queries — no engine changes needed. Group By
            // "Zone - TP (for Group By)" + sum Paid/Billed/Balance Amount to
            // reproduce that page's table.
            'label' => 'TP Paid vs Billed (by Zone)',
            // Perf note (2026-12-26): the TP->zone match is a non-sargable
            // LOWER(TRIM(name)) string join (partner_location_nodes has no
            // usable index for it), so it must only ever be computed ONCE,
            // not once per payment/invoice row. Factored into its own
            // subquery below, joined by tp_id. The trailing no-op LIMIT is
            // required: without it MariaDB "merges"/inlines this subquery
            // back into the outer UNION branches (confirmed via EXPLAIN),
            // silently re-running the expensive string join per row anyway
            // (16.3s). The LIMIT disables that merge optimization, forcing a
            // real one-time materialized temp table instead (~1s, verified
            // twice; EXPLAIN then shows the outer join using the temp
            // table's own auto-generated index, type=ref not type=ALL).
            'base_from' => "(
                SELECT pay.payment_date AS record_date,
                       pay.amount AS paid_amount, 0 AS billed_amount, pay.balance_amount AS balance_amount,
                       tpz.tp_id, tpz.tp_name, tpz.tp_mobile, tpz.tp_district, tpz.zone_name
                FROM tp_advance_payments pay
                JOIN (
                    SELECT tp.id AS tp_id, tp.name AS tp_name, tp.mobile AS tp_mobile,
                           COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district) AS tp_district,
                           COALESCE(pz.name, 'No Zone Assigned') AS zone_name
                    FROM territory_partners tp
                    LEFT JOIN partner_location_nodes dn ON dn.depth = 3 AND LOWER(TRIM(dn.name)) = LOWER(TRIM(COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district)))
                    LEFT JOIN partner_zone_districts pzd ON pzd.district_node_id = dn.id
                    LEFT JOIN partner_zones pz ON pz.id = pzd.zone_id
                    LIMIT 18446744073709551615
                ) tpz ON tpz.tp_id = pay.territory_partner_id
                WHERE pay.deleted_at IS NULL

                UNION ALL

                SELECT inv.invoice_date, 0, inv.total_amount, 0,
                       tpz.tp_id, tpz.tp_name, tpz.tp_mobile, tpz.tp_district, tpz.zone_name
                FROM tp_invoices inv
                JOIN (
                    SELECT tp.id AS tp_id, tp.name AS tp_name, tp.mobile AS tp_mobile,
                           COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district) AS tp_district,
                           COALESCE(pz.name, 'No Zone Assigned') AS zone_name
                    FROM territory_partners tp
                    LEFT JOIN partner_location_nodes dn ON dn.depth = 3 AND LOWER(TRIM(dn.name)) = LOWER(TRIM(COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district)))
                    LEFT JOIN partner_zone_districts pzd ON pzd.district_node_id = dn.id
                    LEFT JOIN partner_zones pz ON pz.id = pzd.zone_id
                    LIMIT 18446744073709551615
                ) tpz ON tpz.tp_id = inv.territory_partner_id
            ) pvb",
            'scope_where' => '1=1',
            'scope_types' => '',
            'default_order' => 'pvb.record_date DESC',
            'fields' => [
                'zone_name'      => ['label' => 'Zone',                          'expr' => 'pvb.zone_name',    'type' => 'string'],
                'tp_name'        => ['label' => 'Territory Partner',             'expr' => 'pvb.tp_name',      'type' => 'string'],
                'tp_mobile'      => ['label' => 'Number',                        'expr' => 'pvb.tp_mobile',    'type' => 'string'],
                'tp_district'    => ['label' => 'District',                      'expr' => 'pvb.tp_district',  'type' => 'string'],
                'zone_and_tp'    => ['label' => 'Zone - TP (for Group By)',      'expr' => "CONCAT(pvb.zone_name, ' - ', pvb.tp_name)", 'type' => 'string'],
                'zone_district_tp' => ['label' => 'Zone - District - TP (for Group By)', 'expr' => "CONCAT(pvb.zone_name, ' - ', pvb.tp_district, ' - ', pvb.tp_name)", 'type' => 'string'],
                'record_date'    => ['label' => 'Record Date',                   'expr' => 'pvb.record_date',  'type' => 'date'],
                'paid_amount'    => ['label' => 'Paid Amount',                   'expr' => 'pvb.paid_amount',  'type' => 'number'],
                'billed_amount'  => ['label' => 'Billed Amount',                 'expr' => 'pvb.billed_amount','type' => 'number'],
                'balance_amount' => ['label' => 'Balance Amount',                'expr' => 'pvb.balance_amount','type' => 'number'],
                // 2026-12-26, user-requested: Balance = Total Advance Paid - Total
                // Purchase/Invoice Amount, computed per record (not pulled from
                // tp_advance_payments.balance_amount, which is a different,
                // unrelated figure — see 'balance_amount' above). Safe to SUM
                // under Group By: SUM(paid)-SUM(billed) = SUM(paid-billed), since
                // each UNION'd record only ever has one side non-zero.
                'balance_calc'   => ['label' => 'Balance (Paid - Billed)',       'expr' => '(pvb.paid_amount - pvb.billed_amount)', 'type' => 'number'],
            ],
            'filters' => [
                'date_from' => ['label' => 'From Date', 'type' => 'date', 'sql' => 'pvb.record_date >= ?', 'param_type' => 's'],
                'date_to'   => ['label' => 'To Date',   'type' => 'date', 'sql' => 'pvb.record_date <= ?', 'param_type' => 's'],
                'zone_name' => ['label' => 'Zone contains',     'type' => 'text', 'sql' => 'pvb.zone_name LIKE ?',   'param_type' => 's', 'like' => true],
                'tp_name'   => ['label' => 'TP Name contains',  'type' => 'text', 'sql' => 'pvb.tp_name LIKE ?',     'param_type' => 's', 'like' => true],
                'district'  => ['label' => 'District contains', 'type' => 'text', 'sql' => 'pvb.tp_district LIKE ?', 'param_type' => 's', 'like' => true],
            ],
        ],
        'cp_invoices' => [
            // 2026-12-26, user-requested: full company-login survey turned up
            // Channel Partner invoicing (`manage-cp-invoices.php`/
            // `export-cp-invoices-xlsx.php`) as a whole business line with no
            // Custom Report coverage yet (every data source so far is TP/DM
            // side) — added as its own flat source, same pattern as the rest.
            'label' => 'Channel Partner Invoices',
            'base_from' => "cp_invoices cpi
                JOIN channel_partners cp ON cp.id = cpi.channel_partner_id
                LEFT JOIN company_godown gd ON gd.id = cpi.source_godown_id",
            'scope_where' => '1=1',
            'scope_types' => '',
            'default_order' => 'cpi.invoice_date DESC, cpi.id DESC',
            'fields' => [
                'cp_name'      => ['label' => 'Channel Partner', 'expr' => 'cp.name', 'type' => 'string'],
                'cp_code'      => ['label' => 'CP Code',         'expr' => 'cp.cp_id', 'type' => 'string'],
                'cp_district'  => ['label' => 'District',        'expr' => "COALESCE(NULLIF(cp.delivery_district,''), cp.branch_district)", 'type' => 'string'],
                'invoice_number' => ['label' => 'Invoice Number', 'expr' => 'cpi.invoice_number', 'type' => 'string'],
                'invoice_date' => ['label' => 'Invoice Date',    'expr' => 'cpi.invoice_date', 'type' => 'date'],
                'product_type' => ['label' => 'Product Type',    'expr' => 'cpi.product_type', 'type' => 'string'],
                'total_amount' => ['label' => 'Total Amount',    'expr' => 'cpi.total_amount', 'type' => 'number'],
                'discount_amount' => ['label' => 'Discount',     'expr' => 'cpi.discount_amount', 'type' => 'number'],
                'godown_name'  => ['label' => 'Source Godown',   'expr' => "COALESCE(gd.gname, 'Na')", 'type' => 'string'],
            ],
            'filters' => [
                'date_from' => ['label' => 'From Date', 'type' => 'date', 'sql' => 'cpi.invoice_date >= ?', 'param_type' => 's'],
                'date_to'   => ['label' => 'To Date',   'type' => 'date', 'sql' => 'cpi.invoice_date <= ?', 'param_type' => 's'],
                'cp_name'   => ['label' => 'CP Name contains', 'type' => 'text', 'sql' => 'cp.name LIKE ?', 'param_type' => 's', 'like' => true],
                'product_type' => ['label' => 'Product Type', 'type' => 'select', 'sql' => 'cpi.product_type = ?', 'param_type' => 's',
                                    'options' => ['napkin' => 'Napkin', 'diaper' => 'Diaper']],
            ],
        ],
        'dm_get_order_conversion' => [
            // 2026-12-26, user-requested: "DM evvalavu Get Order ottu irukanga
            // andha date range la, adhula evvalavu convert aagi irukku, Napkin
            // ku evvalavu Diaper ku evvalavu nu split" — one row per DM visit
            // (deduped from ms_orders' multiple product-line rows via
            // `o.id = MIN(id) per order_id`, same dedup idea as
            // manage-orders.php's own grouping), joined to tp_orders via
            // order_id to flag whether that visit ever got invoiced
            // (is_converted). Group By "Category" + sum Get Order/Converted to
            // get exactly the Napkin/Diaper split asked for.
            //
            // Category quirk (pre-existing in ms_orders, not introduced here):
            // `order_category` is only populated on "No Order" visits (what the
            // DM was checking); a real "Get Order" (new_order='yes') visit's
            // category must come from the ordered product's own
            // `products.category` instead — handled by the CASE expr below.
            // ~0.1% of visits (4 of ~3,280 checked) place both Napkin AND
            // Diaper product lines under one order_id; the dedup above picks
            // only the first line's category for those rare mixed visits, a
            // known, accepted approximation (same spirit as this file's other
            // documented data-shape tradeoffs).
            'label' => 'DM Get Order Conversion (Napkin/Diaper)',
            'base_from' => "ms_orders o FORCE INDEX (idx_order_date)
                LEFT JOIN marketing_staff m ON m.id = o.ms_id
                LEFT JOIN territory_partners tp ON tp.id = o.tp_id
                LEFT JOIN shop s ON s.id = o.shop_id
                LEFT JOIN partner_location_nodes dn ON dn.id = s.district_id
                LEFT JOIN products p ON p.id = o.pr_id",
            'scope_where' => "o.id = (SELECT MIN(o2.id) FROM ms_orders o2 WHERE o2.order_id = o.order_id)",
            'scope_types' => '',
            'default_order' => 'o.order_date DESC',
            'fields' => [
                'order_date'   => ['label' => 'Order Date',      'expr' => 'o.order_date', 'type' => 'date'],
                'dm_name'      => ['label' => 'DM Name',         'expr' => "COALESCE(m.ms_name, 'Na')", 'type' => 'string'],
                'shop_name'    => ['label' => 'Shop Name',       'expr' => "COALESCE(s.name, 'Na')", 'type' => 'string'],
                'district'     => ['label' => 'Shop District',   'expr' => "COALESCE(dn.name, 'Na')", 'type' => 'string'],
                // 2026-12-26, real bug found via user report ("DM NAME CHOOSE
                // PANNA AVANGA EDUTHU IRUKA DISTRICT VARALA" — picking a DM,
                // their own district doesn't show): 'district' above is the
                // VISITED SHOP's own registered district, which is often
                // unreliable/scattered data (confirmed: many shops share
                // near-identical GPS coordinates yet are tagged to different
                // districts) — a single DM's visits can span dozens of
                // "shop districts" in one week purely from this bad data,
                // nothing to do with the DM. The DM's OWN assigned territory
                // lives in `marketing_staff_locations` (same table
                // marketing/include/AssignedLocations.php reads) — not
                // joined here before. GROUP_CONCAT handles a DM assigned to
                // more than one location node.
                'dm_district'  => ['label' => "DM's Assigned District", 'expr' =>
                    "COALESCE((SELECT GROUP_CONCAT(DISTINCT pln2.name ORDER BY pln2.name SEPARATOR ', ')
                               FROM marketing_staff_locations msl2
                               JOIN partner_location_nodes pln2 ON pln2.id = msl2.location_id
                               WHERE msl2.ms_id = o.ms_id), 'Na')", 'type' => 'string'],
                'tp_name'      => ['label' => 'TP Assigned',     'expr' => "COALESCE(tp.name, 'Not Assigned')", 'type' => 'string'],
                'category'     => ['label' => 'Category', 'expr' =>
                    "(CASE WHEN o.new_order='yes' AND p.category='napkin' THEN 'Napkin'
                           WHEN o.new_order='yes' AND p.category='diaper' THEN 'Diaper'
                           WHEN o.new_order<>'yes' AND o.order_category='napkin' THEN 'Napkin'
                           WHEN o.new_order<>'yes' AND o.order_category='diaper' THEN 'Diaper'
                           ELSE 'Na' END)", 'type' => 'string'],
                'new_order_display' => ['label' => 'Order Placed?', 'expr' => "IF(o.new_order='yes','Yes','No')", 'type' => 'string'],
                'is_get_order' => ['label' => 'Get Order Count',  'expr' => "IF(o.new_order='yes',1,0)", 'type' => 'number'],
                'is_converted' => ['label' => 'Converted Count',  'expr' =>
                    "COALESCE((SELECT MAX(CASE WHEN t.invoiced_inv_id IS NOT NULL AND t.voided_at IS NULL THEN 1 ELSE 0 END) FROM tp_orders t WHERE t.order_id = o.order_id), 0)",
                    'type' => 'number'],
            ],
            'filters' => [
                'date_from' => ['label' => 'From Date', 'type' => 'date', 'sql' => 'o.order_date >= ?', 'param_type' => 's'],
                'date_to'   => ['label' => 'To Date',   'type' => 'date', 'sql' => 'o.order_date <= ?', 'param_type' => 's'],
                'ms_id'     => ['label' => 'DM', 'type' => 'ms_select', 'sql' => 'o.ms_id = ?', 'param_type' => 'i'],
                'district'  => ['label' => 'Shop District',  'type' => 'district_select', 'sql' => 's.district_id = ?', 'param_type' => 'i'],
                'dm_district' => ['label' => "DM's Assigned District", 'type' => 'district_select', 'param_type' => 'i', 'sql' =>
                    'EXISTS (SELECT 1 FROM marketing_staff_locations msl3 WHERE msl3.ms_id = o.ms_id AND msl3.location_id = ?)'],
                'new_order' => ['label' => 'Order Placed?', 'type' => 'select', 'sql' => "o.new_order = ?", 'param_type' => 's',
                                 'options' => ['yes' => 'Yes (Get Order)', 'no' => 'No Order']],
            ],
        ],
        'firka_status' => [
            // 2026-12-26, user-requested: per-Firka Vacant/Filled status —
            // "evvalavu vacant evvalavu filled... filled la ethana TP,
            // athula evvalavu active" — one row per Firka (depth 6 location
            // node) with TP count and active-TP count. Mirrors the exact
            // Filled/Vacant definition dashboard-total-flow-data.php already
            // uses ("filled" = at least one TP assigned, active or not),
            // via the same territory_partner_locations join, so this can
            // never disagree with that dashboard's own figures.
            // Firka(depth 6)->Taluk(5)->Division(4)->District(3) is a FIXED
            // 3-hop walk (partner_location_layers has exactly 6 depths,
            // confirmed via SHOW/COUNT), done here as plain JOINs — never a
            // recursive CTE on this table, which has hung this app for 50+
            // minutes before (see dashboard-total-flow-data.php's own doc
            // comment). Pre-aggregated per Firka in base_from (same pattern
            // as tp_paid_vs_billed) so every field below is a simple column
            // read, not a raw per-TP-row join the engine would need to
            // re-aggregate itself.
            'label' => 'Firka Status (Vacant / Filled + TP Count)',
            'base_from' => "(
                SELECT fk.id AS firka_id, fk.name AS firka_name,
                       taluk.name AS taluk_name, division.name AS division_name, district.name AS district_name,
                       COUNT(DISTINCT tpl.territory_partner_id) AS tp_count,
                       COUNT(DISTINCT CASE WHEN tp.is_active = 1 THEN tp.id END) AS active_tp_count,
                       IF(COUNT(DISTINCT tpl.territory_partner_id) > 0, 'Filled', 'Vacant') AS status
                FROM partner_location_nodes fk
                LEFT JOIN partner_location_nodes taluk ON taluk.id = fk.parent_id
                LEFT JOIN partner_location_nodes division ON division.id = taluk.parent_id
                LEFT JOIN partner_location_nodes district ON district.id = division.parent_id
                LEFT JOIN territory_partner_locations tpl ON tpl.location_id = fk.id
                LEFT JOIN territory_partners tp ON tp.id = tpl.territory_partner_id
                WHERE fk.depth = 6
                GROUP BY fk.id
            ) fs",
            'scope_where' => '1=1',
            'scope_types' => '',
            'default_order' => 'fs.district_name ASC, fs.firka_name ASC',
            'fields' => [
                'firka_name'      => ['label' => 'Firka',           'expr' => 'fs.firka_name',     'type' => 'string'],
                'taluk_name'      => ['label' => 'Taluk',           'expr' => "COALESCE(fs.taluk_name, 'Na')", 'type' => 'string'],
                'division_name'   => ['label' => 'Division',        'expr' => "COALESCE(fs.division_name, 'Na')", 'type' => 'string'],
                'district_name'   => ['label' => 'District',        'expr' => "COALESCE(fs.district_name, 'Na')", 'type' => 'string'],
                'status'          => ['label' => 'Status',          'expr' => 'fs.status',         'type' => 'string'],
                'tp_count'        => ['label' => 'TP Count',        'expr' => 'fs.tp_count',        'type' => 'number'],
                'active_tp_count' => ['label' => 'Active TP Count', 'expr' => 'fs.active_tp_count', 'type' => 'number'],
            ],
            'filters' => [
                'status'   => ['label' => 'Status', 'type' => 'select', 'sql' => 'fs.status = ?', 'param_type' => 's',
                                'options' => ['Vacant' => 'Vacant', 'Filled' => 'Filled']],
                'district' => ['label' => 'District contains', 'type' => 'text', 'sql' => 'fs.district_name LIKE ?', 'param_type' => 's', 'like' => true],
                'taluk'    => ['label' => 'Taluk contains',    'type' => 'text', 'sql' => 'fs.taluk_name LIKE ?',    'param_type' => 's', 'like' => true],
                'firka'    => ['label' => 'Firka Name contains', 'type' => 'text', 'sql' => 'fs.firka_name LIKE ?', 'param_type' => 's', 'like' => true],
            ],
        ],
    ];
}

// 2026-12-28, user-requested: "enakku irukkura datas ellam vechu customized
// ahh ready pannura matthiri ketta na oru oru times ukitta solli atha nee
// report option la atukku aprm panuura mathiri irukku" — the single-source
// "Report" dropdown above kept growing one fixed entry per request; what the
// user actually wants is to freely COMBINE several modules into one report
// themselves. Module groups (see buildModuleGroupQuery()'s own doc comment
// in shared/CustomReportEngine.php) are the mechanism: one base entity (here,
// one row per Territory Partner) plus any number of optional modules the
// user ticks on, each a pre-aggregated LEFT JOIN so the TP row never
// explodes. TP-based and DM-based modules are kept as separate, non-
// cross-joinable groups (different grain/relationship) — this is the first
// group (tp_group); a dm_group can be added later the same way.
function companyCustomReportModuleGroups(): array {
    return [
        'tp_group' => [
            'label' => 'Territory Partner — Combined View',
            'base_from' => "territory_partners tp",
            'base_where' => 'tp.deleted_at IS NULL',
            'default_order' => 'tp.name ASC',
            'label_field' => 'tp.name',
            // 2026-12-28, user-reported ("ellathaium proper ah epadi venalum
            // customised pannipa apdi venum" — everything should be properly
            // combinable, however they want): base fields expanded with the
            // rest of the Territory Partners (Master List) columns, since
            // those need no module (tp is already the base row, no join risk)
            // — only truly separate-entity data (Sales BDM, Marketing Staff,
            // Channel Partner Invoices, Firka Status master lists) stays out,
            // because those aren't actually about any one TP in the schema
            // (see the function's own doc comment above for why).
            'base_fields' => [
                'tp_mobile'    => ['label' => 'Mobile',            'expr' => 'tp.mobile', 'type' => 'string'],
                'tp_tpid'      => ['label' => 'TP ID',             'expr' => 'tp.tp_id', 'type' => 'string'],
                'tp_company'   => ['label' => 'Company Name',      'expr' => 'tp.company_name', 'type' => 'string'],
                'tp_email'     => ['label' => 'Email',             'expr' => 'tp.email', 'type' => 'string'],
                'tp_district'  => ['label' => 'District',          'expr' => "COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district)", 'type' => 'string'],
                'tp_zone'      => ['label' => 'Zone',              'expr' =>
                    "COALESCE((SELECT pz.name FROM partner_location_nodes dn
                               LEFT JOIN partner_zone_districts pzd ON pzd.district_node_id = dn.id
                               LEFT JOIN partner_zones pz ON pz.id = pzd.zone_id
                               WHERE dn.depth = 3 AND LOWER(TRIM(dn.name)) = LOWER(TRIM(COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district)))
                               LIMIT 1), 'No Zone Assigned')", 'type' => 'string'],
                'tp_active'    => ['label' => 'Active',            'expr' => "IF(tp.is_active=1,'Yes','No')", 'type' => 'string'],
                'tp_stock_init'=> ['label' => 'Stock Initialized', 'expr' => "IF(tp.stock_initialized=1,'Yes','No')", 'type' => 'string'],
                'tp_created_at'=> ['label' => 'Created At',        'expr' => 'tp.created_at', 'type' => 'date'],
                'tp_last_login'=> ['label' => 'Last Login',        'expr' => 'tp.last_login', 'type' => 'date'],
                // Not a DB column — every row shows the same value (today's
                // date), for a report's own "as of" column. 2026-12-30.
                'report_date'  => ['label' => 'Date',              'expr' => 'CURDATE()', 'type' => 'date'],
            ],
            'filters' => [
                'district'  => ['label' => 'District contains', 'type' => 'text', 'sql' => "COALESCE(NULLIF(tp.assigned_district,''), tp.branch_district) LIKE ?", 'param_type' => 's', 'like' => true],
                'is_active' => ['label' => 'Active Only', 'type' => 'select', 'sql' => 'tp.is_active = ?', 'param_type' => 'i',
                                 'options' => ['1' => 'Active', '0' => 'Inactive']],
            ],
            'modules' => [
                'target' => [
                    'label' => 'Target (Firka Assignments)',
                    'date_pairs' => 0, // a Target assignment isn't date-scoped, unlike the other modules
                    'join' => "
                        LEFT JOIN (
                            SELECT tpl.territory_partner_id, SUM(pln.target_amount) AS target_amt
                            FROM territory_partner_locations tpl
                            JOIN partner_location_nodes pln ON pln.id = tpl.location_id AND pln.depth = 6
                            GROUP BY tpl.territory_partner_id
                        ) tgt ON tgt.territory_partner_id = tp.id",
                    'fields' => [
                        'target_amount' => ['label' => 'Target Amount', 'expr' => 'COALESCE(tgt.target_amt, 0)', 'type' => 'number'],
                    ],
                ],
                // 2026-12-30, user-requested exact register columns ("Target
                // December month / Advance amount paid / Billed amount /
                // Pending billing amount (paid - billed) / Balance amount
                // (target - paid)") as one self-contained module — its own
                // copy of the Target/Paid/Billed joins (not reusing 'target'/
                // 'paid_billed' above) so it works whether or not those two
                // modules are also ticked, and the 2 calculated columns never
                // depend on another module's join alias existing in the SQL.
                'monthly_summary' => [
                    'label' => 'Monthly Target vs Payment Summary (Target / Advance Paid / Billed / Pending Billing / Balance)',
                    'date_pairs' => 2, // one pair for the Paid subquery, one for the Billed subquery (Target has none)
                    'join' => "
                        LEFT JOIN (
                            SELECT tpl.territory_partner_id, SUM(pln.target_amount) AS target_amt
                            FROM territory_partner_locations tpl
                            JOIN partner_location_nodes pln ON pln.id = tpl.location_id AND pln.depth = 6
                            GROUP BY tpl.territory_partner_id
                        ) ms_tgt ON ms_tgt.territory_partner_id = tp.id
                        LEFT JOIN (
                            SELECT territory_partner_id, SUM(amount) AS paid_amt
                            FROM tp_advance_payments
                            WHERE deleted_at IS NULL
                              AND payment_date >= COALESCE(?, '1900-01-01') AND payment_date <= COALESCE(?, '2999-12-31')
                            GROUP BY territory_partner_id
                        ) ms_paid ON ms_paid.territory_partner_id = tp.id
                        LEFT JOIN (
                            SELECT territory_partner_id, SUM(total_amount) AS billed_amt
                            FROM tp_invoices
                            WHERE invoice_date >= COALESCE(?, '1900-01-01') AND invoice_date <= COALESCE(?, '2999-12-31')
                            GROUP BY territory_partner_id
                        ) ms_bill ON ms_bill.territory_partner_id = tp.id",
                    'fields' => [
                        'ms_target_amount'   => ['label' => 'Target Amount',          'expr' => 'COALESCE(ms_tgt.target_amt, 0)', 'type' => 'number'],
                        'ms_paid_amount'     => ['label' => 'Advance Amount Paid',    'expr' => 'COALESCE(ms_paid.paid_amt, 0)', 'type' => 'number'],
                        'ms_billed_amount'   => ['label' => 'Billed Amount',          'expr' => 'COALESCE(ms_bill.billed_amt, 0)', 'type' => 'number'],
                        'ms_pending_billing' => ['label' => 'Pending Billing Amount (Advance Paid - Billed)', 'expr' => '(COALESCE(ms_paid.paid_amt,0) - COALESCE(ms_bill.billed_amt,0))', 'type' => 'number'],
                        'ms_balance_amount'  => ['label' => 'Balance Amount (Target - Advance Paid)',         'expr' => '(COALESCE(ms_tgt.target_amt,0) - COALESCE(ms_paid.paid_amt,0))', 'type' => 'number'],
                    ],
                ],
                'paid_billed' => [
                    'label' => 'Paid vs Billed (TP Advance Payments / TP Invoices)',
                    'date_pairs' => 2,
                    'join' => "
                        LEFT JOIN (
                            SELECT territory_partner_id, SUM(amount) AS paid_amt, SUM(balance_amount) AS balance_amt
                            FROM tp_advance_payments
                            WHERE deleted_at IS NULL
                              AND payment_date >= COALESCE(?, '1900-01-01') AND payment_date <= COALESCE(?, '2999-12-31')
                            GROUP BY territory_partner_id
                        ) pb_pay ON pb_pay.territory_partner_id = tp.id
                        LEFT JOIN (
                            SELECT territory_partner_id, SUM(total_amount) AS billed_amt
                            FROM tp_invoices
                            WHERE invoice_date >= COALESCE(?, '1900-01-01') AND invoice_date <= COALESCE(?, '2999-12-31')
                            GROUP BY territory_partner_id
                        ) pb_inv ON pb_inv.territory_partner_id = tp.id",
                    'fields' => [
                        'paid_amount'    => ['label' => 'Paid Amount',    'expr' => 'COALESCE(pb_pay.paid_amt, 0)',    'type' => 'number'],
                        'billed_amount'  => ['label' => 'Billed Amount',  'expr' => 'COALESCE(pb_inv.billed_amt, 0)',  'type' => 'number'],
                        'balance_amount' => ['label' => 'Balance Amount', 'expr' => 'COALESCE(pb_pay.balance_amt, 0)', 'type' => 'number'],
                    ],
                ],
                'shop_invoices' => [
                    'label' => 'Shop Invoices (TP → Shop)',
                    'date_pairs' => 1,
                    // Perf note (2026-12-28): joining ON si.from_user_id = CAST(tp.id
                    // AS CHAR) forced MariaDB to skip its own auto-index on this
                    // derived table (the CAST sits on the OUTER side of the ON
                    // clause, which blocks the optimizer from building/using a key
                    // on the derived table's int-typed from_user_id) — confirmed via
                    // EXPLAIN: fell back to a full "Using join buffer (flat, BNL
                    // join)" scan of all 36k+ grouped rows per query. Moving the
                    // CAST inside the subquery's own SELECT/GROUP BY instead (so the
                    // join itself compares two plain ints) lets MariaDB build its
                    // usual key0 covering index on the derived table — EXPLAIN then
                    // shows type=ref (not ALL/BNL), and measured wall-clock time for
                    // the whole tp_group query dropped from ~276ms to ~95ms with
                    // every module+field selected, on this project's existing data
                    // volume (74k user_invoice rows) — no new index, no extra
                    // storage, same existing user_invoice indexes used.
                    'join' => "
                        LEFT JOIN (
                            SELECT CAST(from_user_id AS UNSIGNED) AS from_user_id, COUNT(*) AS invoice_count, SUM(total) AS invoice_total
                            FROM user_invoice
                            WHERE from_user_type = 'territory_partner' AND to_user_type = 'shop'
                              AND date >= COALESCE(?, '1900-01-01') AND date <= COALESCE(?, '2999-12-31')
                            GROUP BY CAST(from_user_id AS UNSIGNED)
                        ) si ON si.from_user_id = tp.id",
                    'fields' => [
                        'shop_invoice_count' => ['label' => 'Shop Invoice Count', 'expr' => 'COALESCE(si.invoice_count, 0)', 'type' => 'number'],
                        'shop_invoice_total' => ['label' => 'Shop Invoice Total', 'expr' => 'COALESCE(si.invoice_total, 0)', 'type' => 'number'],
                    ],
                ],
                // 2026-12-31: folds company/tp-target-achievers-report.php's
                // standalone page into Custom Report, per user request ("ithu
                // vera onnu venam, custom report la kondu va") — same formula
                // as that page: Target Amount = SUM(target_amount) across
                // every Firka assigned to the TP (own copy of the 'target'
                // module's join, not shared, same reasoning as
                // 'monthly_summary' above), judged against Shop Invoice
                // amount (TP -> Shop) in the picked date range, Napkin/Diaper
                // split via user_invoice_items.products.category. "Met
                // Target?" is a plain Yes/No column here — unlike the old
                // page, this flat one-row-per-TP table doesn't filter out
                // non-achievers (Custom Report has no per-row HAVING concept);
                // user sorts/filters "Met Target?" or "% Achieved" themselves.
                // The old page's per-shop-invoice drill-down modal isn't
                // replicated — the existing 'TP Shop Invoices (All TPs)'
                // single-entity report (top of this file) already gives that,
                // filterable by TP + date range.
                'tp_shopwise_target_achiever' => [
                    'label' => 'TP Shop-wise Target Achiever (Target vs Napkin/Diaper Shop Invoiced)',
                    'date_pairs' => 1,
                    'join' => "
                        LEFT JOIN (
                            SELECT tpl.territory_partner_id, SUM(pln.target_amount) AS target_amt
                            FROM territory_partner_locations tpl
                            JOIN partner_location_nodes pln ON pln.id = tpl.location_id AND pln.depth = 6
                            GROUP BY tpl.territory_partner_id
                        ) tsa_tgt ON tsa_tgt.territory_partner_id = tp.id
                        LEFT JOIN (
                            SELECT ui.from_user_id AS tp_id,
                                   SUM(ui.total) AS achieved_amt,
                                   SUM((SELECT COALESCE(SUM(uii.total), 0) FROM user_invoice_items uii
                                        JOIN products p ON p.id = uii.pr_id
                                        WHERE uii.inv_id = ui.inv_id AND p.category = 'napkin')) AS napkin_amt,
                                   SUM((SELECT COALESCE(SUM(uii.total), 0) FROM user_invoice_items uii
                                        JOIN products p ON p.id = uii.pr_id
                                        WHERE uii.inv_id = ui.inv_id AND p.category = 'diaper')) AS diaper_amt
                            FROM user_invoice ui
                            WHERE ui.from_user_type = 'territory_partner' AND ui.to_user_type = 'shop'
                              AND ui.sub_total > 0
                              AND ui.date >= COALESCE(?, '1900-01-01') AND ui.date <= COALESCE(?, '2999-12-31')
                            GROUP BY ui.from_user_id
                        ) tsa_inv ON tsa_inv.tp_id = tp.id",
                    'fields' => [
                        'tsa_target_amount'   => ['label' => 'Target Amount',                       'expr' => 'COALESCE(tsa_tgt.target_amt, 0)', 'type' => 'number'],
                        'tsa_napkin_invoiced' => ['label' => 'Napkin Invoiced (Shop)',               'expr' => 'COALESCE(tsa_inv.napkin_amt, 0)', 'type' => 'number'],
                        'tsa_napkin_points'   => ['label' => 'Napkin Points (0.1%)',                 'expr' => 'ROUND(COALESCE(tsa_inv.napkin_amt, 0) * 0.001, 2)', 'type' => 'number'],
                        'tsa_diaper_invoiced' => ['label' => 'Diaper Invoiced (Shop)',               'expr' => 'COALESCE(tsa_inv.diaper_amt, 0)', 'type' => 'number'],
                        'tsa_total_invoiced'  => ['label' => 'Total Invoiced (Shop)',                'expr' => 'COALESCE(tsa_inv.achieved_amt, 0)', 'type' => 'number'],
                        'tsa_pct_achieved'    => ['label' => '% Achieved',                           'expr' => "IF(COALESCE(tsa_tgt.target_amt,0) > 0, ROUND(COALESCE(tsa_inv.achieved_amt,0) / tsa_tgt.target_amt * 100, 1), 0)", 'type' => 'number'],
                        'tsa_met_target'      => ['label' => 'Met Target?',                          'expr' => "IF(COALESCE(tsa_tgt.target_amt,0) > 0 AND COALESCE(tsa_inv.achieved_amt,0) >= tsa_tgt.target_amt, 'Yes', 'No')", 'type' => 'string'],
                    ],
                ],
                'dm_orders' => [
                    'label' => 'DM Orders Assigned to this TP (incl. Napkin/Diaper split)',
                    'date_pairs' => 1,
                    // Napkin/Diaper split mirrors dm_get_order_conversion's own
                    // category logic (order_category is only populated on
                    // No-Order visits — a real Get Order's category comes from
                    // the ordered product's own products.category instead).
                    // Known, accepted approximation carried over from that
                    // report: a visit with BOTH Napkin and Diaper product
                    // lines (rare, ~0.1% of visits) counts toward both splits
                    // here rather than being deduped to one — it genuinely did
                    // place both, so this is arguably more honest than picking
                    // only the first line, just a different tradeoff.
                    'join' => "
                        LEFT JOIN (
                            SELECT o.tp_id, COUNT(DISTINCT o.order_id) AS visit_count,
                                   COUNT(DISTINCT CASE WHEN o.new_order = 'yes' THEN o.order_id END) AS get_order_count,
                                   COUNT(DISTINCT CASE WHEN o.new_order = 'yes' AND p.category = 'napkin' THEN o.order_id END) AS napkin_order_count,
                                   COUNT(DISTINCT CASE WHEN o.new_order = 'yes' AND p.category = 'diaper' THEN o.order_id END) AS diaper_order_count
                            FROM ms_orders o
                            LEFT JOIN products p ON p.id = o.pr_id
                            WHERE o.tp_id IS NOT NULL
                              AND o.order_date >= COALESCE(?, '1900-01-01') AND o.order_date <= COALESCE(?, '2999-12-31')
                            GROUP BY o.tp_id
                        ) dmo ON dmo.tp_id = tp.id",
                    'fields' => [
                        'dm_visit_count'        => ['label' => 'DM Visit Count',       'expr' => 'COALESCE(dmo.visit_count, 0)',        'type' => 'number'],
                        'dm_get_order_count'    => ['label' => 'DM Get Order Count',   'expr' => 'COALESCE(dmo.get_order_count, 0)',    'type' => 'number'],
                        'dm_napkin_order_count' => ['label' => 'DM Napkin Get-Orders', 'expr' => 'COALESCE(dmo.napkin_order_count, 0)', 'type' => 'number'],
                        'dm_diaper_order_count' => ['label' => 'DM Diaper Get-Orders', 'expr' => 'COALESCE(dmo.diaper_order_count, 0)', 'type' => 'number'],
                    ],
                ],
            ],
        ],
    ];
}

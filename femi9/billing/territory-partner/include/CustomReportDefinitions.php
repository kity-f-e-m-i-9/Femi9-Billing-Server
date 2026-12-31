<?php
// Data-source registry for the TP "Custom Report" builder
// (custom-report.php / custom-report-data.php). Every field/filter a TP can
// pick from an in-browser checkbox list must be whitelisted here first —
// the builder never accepts a raw column name or SQL fragment from the
// browser, only a key that is looked up against this array. To add a new
// report a TP can build reports from, add another top-level entry here;
// nothing else needs to change.
function tpCustomReportDefinitions(): array {
    return [
        'shop_invoices' => [
            'label' => 'Shop Invoices',
            // from_user_id/from_user_type are the TP's own scope, bound as
            // params by the caller — never interpolated here.
            'base_from' => "user_invoice ui
                LEFT JOIN shop s ON s.temp_id = ui.to_user_id
                LEFT JOIN partner_location_nodes dn ON dn.id = s.district_id",
            'scope_where' => "ui.from_user_id = ? AND ui.from_user_type = ? AND ui.to_user_type = 'shop'",
            'scope_types' => 'ss',
            'default_order' => 'ui.date DESC, ui.id DESC',
            'fields' => [
                'inv_number'  => ['label' => 'Invoice Number', 'expr' => 'ui.inv_number',          'type' => 'string'],
                'inv_date'    => ['label' => 'Invoice Date',   'expr' => 'ui.date',                'type' => 'date'],
                'shop_name'   => ['label' => 'Shop Name',      'expr' => 's.name',                 'type' => 'string'],
                'shop_mobile' => ['label' => 'Shop Mobile',    'expr' => 's.mobile_number',         'type' => 'string'],
                'district'    => ['label' => 'District',       'expr' => "COALESCE(dn.name, 'Na')", 'type' => 'string'],
                'sub_total'   => ['label' => 'Sub Total',      'expr' => 'ui.sub_total',            'type' => 'number'],
                'discount'    => ['label' => 'Discount',       'expr' => 'ui.discount',             'type' => 'number'],
                'total'       => ['label' => 'Total Amount',   'expr' => 'ui.total',                'type' => 'number'],
                'status'      => ['label' => 'Status',         'expr' => 'ui.status',               'type' => 'string'],
                'gst_type'    => ['label' => 'GST Type',       'expr' => 'ui.gst_type',             'type' => 'string'],
                'credit'      => ['label' => 'Credit (Days)',  'expr' => 'ui.credit',               'type' => 'number'],
            ],
            'filters' => [
                'date_from' => ['label' => 'From Date', 'type' => 'date',   'sql' => 'ui.date >= ?',  'param_type' => 's'],
                'date_to'   => ['label' => 'To Date',   'type' => 'date',   'sql' => 'ui.date <= ?',  'param_type' => 's'],
                'district'  => ['label' => 'District',  'type' => 'district_select', 'sql' => 's.district_id = ?', 'param_type' => 'i'],
                'status'    => ['label' => 'Status',    'type' => 'select', 'sql' => 'ui.status = ?', 'param_type' => 's',
                                'options' => ['draft' => 'Draft', 'submitted' => 'Submitted', 'cancelled' => 'Cancelled']],
                'shop_name' => ['label' => 'Shop Name contains', 'type' => 'text', 'sql' => 's.name LIKE ?', 'param_type' => 's', 'like' => true],
            ],
        ],
    ];
}

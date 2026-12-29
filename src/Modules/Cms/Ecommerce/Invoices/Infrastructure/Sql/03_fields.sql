-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(141, 14101, 'invoice_number', 'sinv.invoice_number', 'Invoice Number', 1001,
 1, 1, 1, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14101, 'invoice_kind', 'sinv.invoice_kind', 'Invoice Kind', 6001,
 1, 1, 1, 0, 0, 1, 20, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'VAT', NULL, 1, 1, 1),
(141, 14101, 'order_id', 'sinv.order_id', 'Order', 7001,
 1, 1, 0, 0, 0, 1, 30, NULL, 'cms_orders', 't3_mod_orders_records', 'id', 'order_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14101, 'issue_date', 'sinv.issue_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14102, 'payment_status', 'sinv.payment_status', 'Payment Status', 6001,
 1, 1, 1, 0, 0, 1, 10, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'paid', NULL, 1, 1, 1),
(141, 14102, 'grand_total', 'sinv.grand_total', 'Total Gross', 3001,
 1, 1, 1, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(141, 14102, 'currency', 'sinv.currency', 'Currency', 1001,
 1, 1, 1, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14102, 'ksef_number', 'sinv.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14103, 'id', 'sinv.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14103, 'is_shared', 'sinv.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 1, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(141, 14103, 'special_access', 'sinv.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `is_mandatory`      = VALUES(`is_mandatory`),
    `is_readonly`       = VALUES(`is_readonly`),
    `default_value`     = VALUES(`default_value`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);

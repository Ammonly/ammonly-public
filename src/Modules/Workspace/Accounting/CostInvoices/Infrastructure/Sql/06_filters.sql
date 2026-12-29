-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(72, 'all', 'All Purchase Invoices', 'bi bi-file-earmark-arrow-down',
 CONCAT('["internal_number","invoice_number","ksef_number","seller_name","seller_nip",',
   '"grand_total","currency","payment_status","invoice_status","issue_date"]'),
 'issue_date', 'DESC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

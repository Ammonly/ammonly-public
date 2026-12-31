-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(153, 'all', 'All Internal Receipts (PW)', 'bi bi-box-arrow-in-right',
 '["document_number","subject","structure_id","warehouse_id","document_status","operation_date","created_at"]',
 'operation_date', 'DESC', 25, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

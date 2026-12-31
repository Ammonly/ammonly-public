-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(158, 'all', 'All Purchase Orders', 'bi bi-bag-plus',
 CONCAT('["po_number","subject","supplier_id","warehouse_id","po_status",',
   '"grand_total","currency","order_date","expected_delivery_date"]'),
 'order_date', 'DESC', 25, 1, 1, 'public', NULL, 1, 1),
(158, 'pending_delivery', 'Awaiting Delivery', 'bi bi-truck',
 CONCAT('["po_number","subject","supplier_id","warehouse_id","po_status",',
   '"grand_total","currency","expected_delivery_date"]'),
 'expected_delivery_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"po_status","operator":"in","value":"sent,confirmed,partially_received"}]', 1, 1),
(158, 'draft', 'Draft Purchase Orders', 'bi bi-pencil',
 CONCAT('["po_number","subject","supplier_id","warehouse_id","grand_total","currency","order_date"]'),
 'order_date', 'DESC', 25, 0, 1, 'public',
 '[{"field":"po_status","operator":"equals","value":"draft"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions`     = VALUES(`conditions`);

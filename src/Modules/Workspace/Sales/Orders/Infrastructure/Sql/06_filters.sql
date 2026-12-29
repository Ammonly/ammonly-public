-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(69, 'all', 'All Orders', 'bi bi-cart-check',
 CONCAT('["order_number","subject","order_status","sales_document_ref","order_source",',
   '"company_id","grand_total","currency","delivery_date"]'),
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(69, 'unbilled_orders', 'Orders Without Document', 'bi bi-file-earmark-excel',
 CONCAT('["order_number","subject","order_status","sales_document_ref","order_source",',
   '"company_id","grand_total","currency","delivery_date"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"sales_document_ref","operator":"is_empty","value":""}]', 1, 1),
(69, 'in_progress', 'In Progress', 'bi bi-gear',
 CONCAT('["order_number","subject","order_status","sales_document_ref","order_source",',
   '"company_id","grand_total","currency","delivery_date"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"order_status","operator":"equals","value":"in_progress"}]', 1, 1),
(69, 'cms_orders', 'Storefront Orders', 'bi bi-shop',
 CONCAT('["order_number","subject","order_status","sales_document_ref","order_source",',
   '"company_id","grand_total","currency","delivery_date"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"order_source","operator":"equals","value":"shop_sync"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

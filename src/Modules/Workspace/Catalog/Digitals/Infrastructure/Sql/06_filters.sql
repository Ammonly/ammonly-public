-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Digitals - Filters (Module 99: Digitals)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
-- Module 99: Digitals
(99, 'all', 'All Digitals', 'bi bi-cloud-check',
 CONCAT('["digital_name","digital_status","category","sales_price","stock_quantity",',
   '"min_stock_level","stock_min_diff","supplier_id","sku"]'),
 'digital_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(99, 'below_min_stock', 'Below Minimum Stock', 'bi bi-exclamation-triangle-fill',
 CONCAT('["digital_name","sku","supplier_id","stock_quantity",',
   '"min_stock_level","stock_min_diff","purchase_price"]'),
 'stock_min_diff', 'ASC', 25, 0, 1, 'public',
 '[{"field":"min_stock_level","operator":"gt","value":"0"},{"field":"stock_min_diff","operator":"lt","value":"0"}]',
 1, 1),
(99, 'reorder_suggestions', 'Reorder Suggestions (<= 20)', 'bi bi-bag-plus',
 CONCAT('["digital_name","sku","supplier_id","stock_quantity",',
   '"min_stock_level","stock_min_diff","purchase_price"]'),
 'stock_min_diff', 'ASC', 25, 0, 1, 'public',
 '[{"field":"min_stock_level","operator":"gt","value":"0"},{"field":"stock_min_diff","operator":"lte","value":"20"}]',
 1, 1),
(99, 'in_sale', 'In Sale', 'bi bi-cart-check',
 CONCAT('["digital_name","digital_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'digital_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"digital_status","operator":"equals","value":"in_sale"}]', 1, 1),
(99, 'planned', 'Planned', 'bi bi-calendar-plus',
 CONCAT('["digital_name","digital_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'digital_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"digital_status","operator":"equals","value":"planned"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(90, 'all', 'All Products', 'bi bi-box-seam',
 CONCAT('["product_name","product_status","category","sales_price","stock_quantity",',
   '"min_stock_level","stock_min_diff","supplier_id","sku"]'),
 'product_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(90, 'below_min_stock', 'Below Minimum Stock', 'bi bi-exclamation-triangle-fill',
 CONCAT('["product_name","sku","supplier_id","stock_quantity",',
   '"min_stock_level","stock_min_diff","purchase_price"]'),
 'stock_min_diff', 'ASC', 25, 0, 1, 'public',
 '[{"field":"min_stock_level","operator":"gt","value":"0"},{"field":"stock_min_diff","operator":"lt","value":"0"}]',
 1, 1),
(90, 'reorder_suggestions', 'Reorder Suggestions (<= 20)', 'bi bi-bag-plus',
 CONCAT('["product_name","sku","supplier_id","stock_quantity",',
   '"min_stock_level","stock_min_diff","purchase_price"]'),
 'stock_min_diff', 'ASC', 25, 0, 1, 'public',
 '[{"field":"min_stock_level","operator":"gt","value":"0"},{"field":"stock_min_diff","operator":"lte","value":"20"}]',
 1, 1),
(90, 'in_sale', 'In Sale', 'bi bi-tag-fill',
 CONCAT('["product_name","product_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'product_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"product_status","operator":"equals","value":"in_sale"}]', 1, 1),
(90, 'planned', 'Planned', 'bi bi-calendar-plus',
 CONCAT('["product_name","product_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'product_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"product_status","operator":"equals","value":"planned"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

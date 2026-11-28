-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Products - Filters (Modules 90, 91)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
-- Module 90: Products
(90, 'all', 'All Products', 'bi bi-box-seam',
 CONCAT('["product_name","product_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'product_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(90, 'in_sale', 'In Sale', 'bi bi-tag-fill',
 CONCAT('["product_name","product_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'product_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"product_status","operator":"equals","value":"in_sale"}]', 1, 1),
(90, 'planned', 'Planned', 'bi bi-calendar-plus',
 CONCAT('["product_name","product_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'product_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"product_status","operator":"equals","value":"planned"}]', 1, 1),

-- Module 91: Services
(91, 'all', 'All Services', 'bi bi-tools',
 CONCAT('["service_name","service_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'service_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(91, 'in_sale', 'In Sale', 'bi bi-check2-circle',
 CONCAT('["service_name","service_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'service_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"service_status","operator":"equals","value":"in_sale"}]', 1, 1),
(91, 'planned', 'Planned', 'bi bi-calendar-plus',
 CONCAT('["service_name","service_status","category","sales_price",',
   '"manufacturer","sku","owner","special_access"]'),
 'service_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"service_status","operator":"equals","value":"planned"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

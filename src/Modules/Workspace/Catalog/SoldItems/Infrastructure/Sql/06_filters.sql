-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/SoldItems - Filters (Module 92: Sold Items)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(92, 'all', 'All', 'bi bi-box-arrow-up-right',
 CONCAT('["sold_item_no","sold_item_name","item_type","catalog_item_ref","status",',
   '"company_id","identifier","quantity","sold_date","expiry_date","owner"]'),
 'sold_item_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(92, 'products', 'Products', 'bi bi-box-seam',
 CONCAT('["sold_item_no","sold_item_name","catalog_item_ref","status",',
   '"company_id","identifier","quantity","sold_date","expiry_date","owner"]'),
 'sold_item_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"item_type","operator":"equals","value":"product"}]', 1, 1),
(92, 'services', 'Services', 'bi bi-tools',
 CONCAT('["sold_item_no","sold_item_name","catalog_item_ref","status",',
   '"company_id","identifier","quantity","sold_date","expiry_date","owner"]'),
 'sold_item_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"item_type","operator":"equals","value":"service"}]', 1, 1),
(92, 'digitals', 'Digitals', 'bi bi-cloud-check',
 CONCAT('["sold_item_no","sold_item_name","catalog_item_ref","status",',
   '"company_id","identifier","quantity","sold_date","expiry_date","owner"]'),
 'sold_item_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"item_type","operator":"equals","value":"digital"}]', 1, 1),
(92, 'active', 'Active', 'bi bi-check2-all',
 CONCAT('["sold_item_no","sold_item_name","item_type","catalog_item_ref","status",',
   '"company_id","identifier","quantity","sold_date","expiry_date","owner"]'),
 'sold_item_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"active"}]', 1, 1),
(92, 'expired', 'Expired', 'bi bi-exclamation-octagon',
 CONCAT('["sold_item_no","sold_item_name","item_type","catalog_item_ref","status",',
   '"company_id","identifier","quantity","sold_date","expiry_date","owner"]'),
 'expiry_date', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"expired"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Quotes - Filters (Modules 66: Quotes & 69: Orders)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
-- Module 66: Quotes
(66, 'all', 'All Quotes', 'bi bi-file-earmark-text',
 CONCAT('["quote_number","subject","quote_stage","category",',
   '"company_id","grand_total","currency","valid_until"]'),
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(66, 'draft', 'Drafts', 'bi bi-pencil',
 CONCAT('["quote_number","subject","quote_stage","category",',
   '"company_id","grand_total","currency","valid_until"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"quote_stage","operator":"equals","value":"draft"}]', 1, 1),
(66, 'accepted', 'Accepted', 'bi bi-check-circle',
 CONCAT('["quote_number","subject","quote_stage","category",',
   '"company_id","grand_total","currency","valid_until"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"quote_stage","operator":"equals","value":"accepted"}]', 1, 1),

-- Module 69: Orders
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
(69, 'shop_orders', 'Storefront Orders', 'bi bi-shop',
 CONCAT('["order_number","subject","order_status","sales_document_ref","order_source",',
   '"company_id","grand_total","currency","delivery_date"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"order_source","operator":"equals","value":"shop_sync"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

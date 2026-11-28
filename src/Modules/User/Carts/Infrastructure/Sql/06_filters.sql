-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Carts - Filters (Module 103)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(103, 'all', 'All Carts', 'bi bi-cart3',
 '["cart_number","subject","cart_status","identification_type","contact_id","items_count","grand_total","currency"]',
 'created_at', 'DESC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(103, 'active', 'Active Carts', 'bi bi-cart-check',
 '["cart_number","subject","identification_type","contact_id","customer_email","items_count","grand_total"]',
 'last_activity_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"cart_status","operator":"equals","value":"active"}]',
 NULL, 1, 1),
(103, 'abandoned', 'Abandoned Carts', 'bi bi-cart-x',
 '["cart_number","subject","identification_type","contact_id","customer_email","grand_total","last_activity_at"]',
 'last_activity_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"cart_status","operator":"equals","value":"abandoned"}]',
 NULL, 1, 1),
(103, 'checkout_started', 'Checkout Started', 'bi bi-credit-card',
 '["cart_number","subject","contact_id","company_id","grand_total","last_activity_at"]',
 'last_activity_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"cart_status","operator":"equals","value":"checkout_started"}]',
 NULL, 1, 1),
(103, 'converted', 'Converted', 'bi bi-bag-check',
 '["cart_number","subject","cart_status","quote_id","order_id","grand_total"]',
 'updated_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"cart_status","operator":"in","value":["converted_quote","converted_order"]}]',
 NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);

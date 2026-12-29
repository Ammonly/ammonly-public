-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Reviews - Relations (Module 104)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('contacts_reviews', 'Product Reviews', 38, 104, 'contact_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 65, 1, 1),
('companies_reviews', 'Product Reviews', 39, 104, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 65, 1, 1),
('products_reviews', 'Product Reviews', 90, 104, 'product_id', NULL, '1:M',
 '["create","refresh"]', 1, 55, 1, 1),
('services_reviews', 'Product Reviews', 91, 104, 'service_id', NULL, '1:M',
 '["create","refresh"]', 1, 55, 1, 1),
('orders_reviews', 'Product Reviews', 69, 104, 'order_id', NULL, '1:M',
 '["refresh"]', 1, 55, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

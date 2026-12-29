-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Carts - Relations (Module 103)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('contacts_carts', 'Carts', 38, 103, 'contact_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 65, 1, 1),
('companies_carts', 'Carts', 39, 103, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 65, 1, 1),
('opportunities_carts', 'Carts', 86, 103, 'opportunity_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 25, 1, 1),
('carts_opportunities', 'Opportunities', 103, 86, 'cart_id', NULL, '1:M',
 '["refresh"]', 1, 10, 1, 1),
('carts_quotes', 'Quotes', 103, 66, 'cart_id', NULL, '1:M',
 '["refresh"]', 1, 20, 1, 1),
('carts_orders', 'Orders', 103, 69, 'cart_id', NULL, '1:M',
 '["refresh"]', 1, 30, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

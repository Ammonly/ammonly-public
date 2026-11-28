-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Quotes - Relations (Modules 66: Quotes & 69: Orders)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('companies_quotes', 'Quotes', 39, 66, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 40, 1, 1),
('companies_orders', 'Orders', 39, 69, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1),
('opportunities_quotes', 'Quotes', 86, 66, 'opportunity_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1),
('opportunities_orders', 'Orders', 86, 69, 'opportunity_id',
 NULL, '1:M', '["create","refresh"]', 1, 20, 1, 1),
('quotes_orders', 'Orders', 66, 69, 'quote_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);

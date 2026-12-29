-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('companies_quotes', 'Quotes', 39, 66, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 40, 1, 1),
('partners_quotes', 'Quotes', 40, 66, 'partner_id',
 NULL, '1:M', '["create","refresh"]', 1, 40, 1, 1),
('contacts_quotes', 'Quotes', 38, 66, 'contact_id',
 NULL, '1:M', '["create","refresh"]', 1, 40, 1, 1),
('opportunities_quotes', 'Quotes', 86, 66, 'opportunity_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1),
('quotes_carts', 'Carts', 66, 103, 'quote_id',
 NULL, '1:M', '["refresh"]', 1, 30, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);

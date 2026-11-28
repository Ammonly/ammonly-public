-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Newsletter - Relations (Module 95)
-- 1:M tabs on Contacts (38), Companies (39), and Partners (40)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('contacts_newsletter', 'Newsletter', 38, 95, 'contact_id', NULL, '1:M',
 '["create","refresh"]', 1, 80, 1, 1),
('companies_newsletter', 'Newsletter', 39, 95, 'company_id', NULL, '1:M',
 '["create","refresh"]', 1, 80, 1, 1),
('partners_newsletter', 'Newsletter', 40, 95, 'partner_id', NULL, '1:M',
 '["create","refresh"]', 1, 80, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

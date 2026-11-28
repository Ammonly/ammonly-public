-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Relations (Module 56)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `is_active`, `sort_order`, `created_by`, `owner`)
VALUES
('tickets_emails', 'Emails', 50, 56, 'ticket_id', NULL, '1:M', 1, 80, 1, 1),
('contacts_emails', 'Emails', 38, 56, 'contact_id', NULL, '1:M', 1, 90, 1, 1),
('companies_emails', 'Emails', 39, 56, 'company_id', NULL, '1:M', 1, 100, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `is_active` = 1;

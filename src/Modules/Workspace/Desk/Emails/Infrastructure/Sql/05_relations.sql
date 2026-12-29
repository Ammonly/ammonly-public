-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Relations (Module 67: Emails)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`, `created_by`, `owner`)
VALUES
('tickets_emails', 'Emails', 50, 67, 'ticket_id', NULL, '1:M', '["refresh"]', 1, 80, 1, 1),
('contacts_emails', 'Emails', 38, 67, 'contact_id', NULL, '1:M', '["refresh"]', 1, 90, 1, 1),
('companies_emails', 'Emails', 39, 67, 'company_id', NULL, '1:M', '["refresh"]', 1, 100, 1, 1),
('partners_emails', 'Emails', 40, 67, 'partner_id', NULL, '1:M', '["refresh"]', 1, 100, 1, 1),
('contracts_emails', 'Emails', 51, 67, 'contract_id', NULL, '1:M', '["refresh"]', 1, 95, 1, 1),
('projects_emails', 'Emails', 75, 67, 'project_id', NULL, '1:M', '["refresh"]', 1, 95, 1, 1),
('project_tasks_emails', 'Emails', 77, 67, 'task_id', NULL, '1:M', '["refresh"]', 1, 95, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `is_active` = 1;

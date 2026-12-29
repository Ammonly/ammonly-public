-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Companies - Relations (Module 39)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('companies_sub_companies', 'Subsidiaries', 39, 39, 'parent_id', NULL, '1:M',
 '["create","refresh"]', 1, 12, 1, 1),
('companies_documents', 'Documents', 39, 79, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 15, 1, 1),
('companies_calendar', 'Calendar', 39, 84, 'company_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
('companies_work_time', 'Work Time', 39, 78, 'company_id', NULL, '1:M',
 '["create","refresh"]', 1, 25, 1, 1),
('companies_projects', 'Projects', 39, 75, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 30, 1, 1),
('companies_tickets', 'Tickets', 39, 50, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 40, 1, 1),
('companies_contracts', 'Contracts', 39, 51, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 50, 1, 1),
('companies_sold_items', 'Sold Items', 39, 92, 'company_id', NULL, '1:M',
 '["create","refresh"]', 1, 80, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`);

INSERT INTO `t1_core_relation_mm_records`
(`name`, `label`, `source_module_ids`, `target_module_ids`, `intermediate_table`,
 `relation_type`, `view_scope`, `record_limit`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('companies_contacts', 'Contacts', '[39]', '[38]', 't2_rel_companies_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

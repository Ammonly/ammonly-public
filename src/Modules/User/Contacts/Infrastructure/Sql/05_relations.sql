-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Contacts - Relations (Module 38)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('contacts_sub_contacts', 'Subordinate Contacts', 38, 38, 'parent_id', NULL, '1:M',
 '["create","refresh"]', 1, 12, 1, 1),
('contacts_documents', 'Documents', 38, 79, 'contact_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 28, 1, 1),
('contacts_calendar', 'Calendar', 38, 84, 'contact_id', NULL, '1:M',
 '["create","refresh"]', 1, 30, 1, 1),
('contacts_work_time', 'Work Time', 38, 78, 'contact_id', NULL, '1:M',
 '["create","refresh"]', 1, 35, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`);

INSERT INTO `p_core_relation_mm_records`
(`name`, `label`, `source_module_ids`, `target_module_ids`, `intermediate_table`,
 `relation_type`, `view_scope`, `record_limit`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('contacts_companies', 'Companies', '[38]', '[39]', 'c_rel_companies_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 10, 1, 1),
('contacts_campaigns', 'Campaigns', '[38]', '[105]', 'c_rel_campaigns_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 12, 1, 1),
('contacts_opportunities', 'Sales Opportunities', '[38]', '[86]', 'c_rel_opportunities_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 15, 1, 1),
('contacts_partners', 'Partners', '[38]', '[40]', 'c_rel_partners_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 20, 1, 1),
('contacts_tickets', 'Tickets', '[38]', '[50]', 'c_rel_tickets_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 25, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Partners - Relations (Module 40)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('partners_sub_partners', 'Sub-partners', 40, 40, 'parent_id', NULL, '1:M',
 '["create","refresh"]', 1, 12, 1, 1),
('partners_documents', 'Documents', 40, 79, 'partner_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 18, 1, 1),
('partners_inquiries', 'Inquiries', 40, 102, 'partner_id', NULL, '1:M',
 '["create","refresh"]', 1, 55, 1, 1),
('partners_calendar', 'Calendar', 40, 84, 'partner_id', NULL, '1:M',
 '["create","refresh"]', 1, 60, 1, 1),
('partners_work_time', 'Work Time', 40, 78, 'partner_id', NULL, '1:M',
 '["create","refresh"]', 1, 65, 1, 1)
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
('partners_contacts', 'Contacts', '[40]', '[38]', 't2_rel_partners_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Tickets - Relations (Module 50)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(15, 'tickets_work_time', 'Work Time', 50, 78, 'ticket_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
(31, 'tickets_subtickets', 'Subtickets', 50, 50, 'parent_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 15, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('tickets_documents', 'Documents', 50, 79, 'ticket_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 22, 1, 1),
('tickets_calendar', 'Calendar', 50, 84, 'ticket_id', NULL, '1:M',
 '["create","refresh"]', 1, 25, 1, 1),
('tickets_knowledge_base', 'Knowledge Base', 50, 101, 'source_ticket_id', NULL, '1:M',
 '["create","refresh"]', 1, 35, 1, 1),
('sold_items_tickets', 'Tickets', 92, 50, 'sold_item_id', NULL, '1:M',
 '["create","refresh"]', 1, 15, 1, 1)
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
('tickets_contacts', 'Contacts', '[50]', '[38]', 't2_rel_tickets_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

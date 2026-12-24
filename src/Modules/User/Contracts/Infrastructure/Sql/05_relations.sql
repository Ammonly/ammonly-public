-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Contracts - Relations (Module 51)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('partners_contracts', 'Contracts', 40, 51, 'partner_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 50, 1, 1),
('contacts_contracts', 'Contracts', 38, 51, 'contact_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 52, 1, 1),
('contracts_sub_contracts', 'Sub-contracts', 51, 51, 'parent_id', NULL, '1:M',
 '["create","refresh"]', 1, 10, 1, 1),
('contracts_tickets', 'Tickets', 51, 50, 'contract_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 15, 1, 1),
('contracts_projects', 'Projects', 51, 75, 'contract_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 18, 1, 1),
('contracts_work_time', 'Work Time', 51, 78, 'contract_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
('contracts_documents', 'Documents', 51, 79, 'contract_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 25, 1, 1),
('contracts_calendar', 'Calendar', 51, 84, 'contract_id', NULL, '1:M',
 '["create","refresh"]', 1, 28, 1, 1),
('contracts_sold_items', 'Sold Items', 51, 92, 'contract_id', NULL, '1:M',
 '["create","refresh"]', 1, 100, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`);

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Contracts - Relations (Module 51)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('contracts_work_time', 'Work Time', 51, 78, 'contract_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
('contracts_sold_items', 'Sold Items', 51, 92, 'contract_id', NULL, '1:M',
 '["create","refresh"]', 1, 100, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`);

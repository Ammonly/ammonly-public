-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('project_stages_tasks', 'Project Tasks', 76, 77, 'stage_id', NULL, '1:M',
 '["create","refresh"]', 1, 10, 1, 1),
('project_stages_work_time', 'Work Time', 76, 78, 'stage_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
('project_stages_documents', 'Documents', 76, 79, 'stage_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 25, 1, 1),
('project_stages_calendar', 'Calendar', 76, 84, 'stage_id', NULL, '1:M',
 '["create","refresh"]', 1, 30, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

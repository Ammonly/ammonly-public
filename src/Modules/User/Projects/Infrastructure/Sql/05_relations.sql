-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Projects - Relations (Module 75)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(13, 'projects_work_time', 'Work Time', 75, 78, 'project_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('projects_sub_projects', 'Sub-projects', 75, 75, 'parent_id', NULL, '1:M',
 '["create","refresh"]', 1, 8, 1, 1),
('projects_stages', 'Project Stages', 75, 76, 'project_id', NULL, '1:M',
 '["create","refresh"]', 1, 10, 1, 1),
('projects_tasks', 'Project Tasks', 75, 77, 'project_id', NULL, '1:M',
 '["create","refresh"]', 1, 15, 1, 1),
('projects_documents', 'Documents', 75, 79, 'project_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 22, 1, 1),
('projects_calendar', 'Calendar', 75, 84, 'project_id', NULL, '1:M',
 '["create","refresh"]', 1, 25, 1, 1),
('project_stages_tasks', 'Project Tasks', 76, 77, 'stage_id', NULL, '1:M',
 '["create","refresh"]', 1, 10, 1, 1),
('project_stages_work_time', 'Work Time', 76, 78, 'stage_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
('project_stages_documents', 'Documents', 76, 79, 'stage_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 25, 1, 1),
('project_stages_calendar', 'Calendar', 76, 84, 'stage_id', NULL, '1:M',
 '["create","refresh"]', 1, 30, 1, 1),
('project_tasks_subtasks', 'Subtasks', 77, 77, 'parent_task_id', NULL, '1:M',
 '["create","refresh"]', 1, 10, 1, 1),
('project_tasks_work_time', 'Work Time', 77, 78, 'task_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
('project_tasks_documents', 'Documents', 77, 79, 'task_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 25, 1, 1),
('project_tasks_calendar', 'Calendar', 77, 84, 'task_id', NULL, '1:M',
 '["create","refresh"]', 1, 30, 1, 1),
('opportunities_projects', 'Projects', 86, 75, 'opportunity_id', NULL, '1:M',
 '["create","refresh"]', 1, 25, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

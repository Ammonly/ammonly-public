-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Projects - Filters (Modules 75, 76, 77)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
-- Module 75: Projects
(75, 'all', 'All Projects', 'bi bi-kanban',
 '["project_name","project_status","priority","progress","target_end_date","owner","special_access"]',
 'project_name', 'ASC', 25, 1, 1, 'public', NULL, 1, 1),
(75, 'in_progress', 'In Progress', 'bi bi-play-circle',
 '["project_name","priority","progress","start_date","target_end_date","owner","special_access"]',
 'target_end_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"project_status","operator":"equals","value":"in_progress"}]', 1, 1),
(75, 'my_projects', 'My Projects', 'bi bi-person-check',
 '["project_name","project_status","priority","progress","target_end_date","special_access"]',
 'project_name', 'ASC', 25, 0, 1, 'public',
 '[{"field":"owner","operator":"equals_current_user","value":""}]', 1, 1),
(75, 'favorites', 'My Favorites', 'bi bi-star-fill text-warning',
 CONCAT('["is_favorite","project_name","project_type","project_status",',
   '"priority","start_date","target_end_date","special_access"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_favorite","operator":"equals","value":"1"}]', 1, 1),
(75, 'pinned', 'Pinned', 'bi bi-pin-angle-fill text-primary',
 CONCAT('["is_pinned","project_name","project_type","project_status",',
   '"priority","start_date","target_end_date","special_access"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_pinned","operator":"equals","value":"1"}]', 1, 1),

-- Module 76: Project Stages
(76, 'all', 'All Stages', 'bi bi-diagram-3',
 '["stage_name","project_id","stage_status","priority","progress","end_date","owner","special_access"]',
 'end_date', 'ASC', 25, 1, 1, 'public', NULL, 1, 1),

-- Module 77: Project Tasks
(77, 'all', 'All Tasks', 'bi bi-check2-square',
 '["task_name","project_id","stage_id","task_status","priority","end_date","owner","special_access"]',
 'end_date', 'ASC', 25, 1, 1, 'public', NULL, 1, 1),
(77, 'my_tasks', 'My Tasks', 'bi bi-person-check',
 '["task_name","project_id","stage_id","task_status","priority","end_date","special_access"]',
 'end_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"owner","operator":"equals_current_user","value":""}]', 1, 1),
(77, 'in_progress', 'In Progress', 'bi bi-play-circle',
 '["task_name","project_id","stage_id","priority","progress","end_date","owner","special_access"]',
 'end_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"task_status","operator":"equals","value":"in_progress"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);

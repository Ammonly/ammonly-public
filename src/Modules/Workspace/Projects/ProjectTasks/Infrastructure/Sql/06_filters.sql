-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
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

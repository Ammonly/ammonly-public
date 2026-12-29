-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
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
 '[{"field":"is_pinned","operator":"equals","value":"1"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);

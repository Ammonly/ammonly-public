-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Work Time (#78): Filters
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`, `per_page`,
 `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(78, 'all', 'All Entries', 'bi bi-stopwatch',
 '["subject","duration_hours","start_date","work_time_type","status","owner","special_access"]', 'start_date', 'DESC',
 25, 1, 1, 'public', NULL, 1, 1),
(78, 'my_time', 'My Work Time', 'bi bi-person-check',
 '["subject","duration_hours","start_date","work_time_type","status","special_access"]', 'start_date', 'DESC', 25, 0,
 1, 'public', '[{"field":"owner","operator":"equals_current_user","value":""}]', 1, 1),
(78, 'pending', 'Pending Approval', 'bi bi-hourglass-split',
 '["subject","duration_hours","start_date","work_time_type","owner","special_access"]', 'start_date', 'ASC', 25, 0, 1,
 'public', '[{"field":"status","operator":"equals","value":"pending"}]', 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);

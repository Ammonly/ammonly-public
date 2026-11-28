-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/ProcessTargets - Default Filters (Modules 109 & 2109)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(109, 'all', 'All Process Targets', 'bi bi-flag-fill',
 CONCAT('["target_code","name","target_module","metric_type","period_type",',
   '"period_start","period_end","target_value","currency","assignee_user_id","structure_id"]'),
 'period_start', 'DESC', 25, 1, 1, 'public', NULL, 1, 1),
(2109, 'all', 'All Process Targets', 'bi bi-bullseye',
 CONCAT('["target_code","name","target_module","metric_type","period_type",',
   '"period_start","period_end","target_value","currency","assignee_user_id","structure_id"]'),
 'period_start', 'DESC', 25, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

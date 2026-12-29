-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(7701, 77, 'basic', 'Task Details', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(7702, 77, 'planning', 'Planning & Progress', 'bi bi-calendar-check', 20, 0, 1, 1, 1, 1),
(7703, 77, 'description', 'Descriptive Information', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(7704, 77, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

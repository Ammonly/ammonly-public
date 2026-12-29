-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(7501, 75, 'basic', 'Project Details', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(7502, 75, 'planning', 'Additional Information', 'bi bi-cash-coin', 20, 0, 1, 1, 1, 1),
(7503, 75, 'description', 'Descriptive Information', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(7504, 75, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

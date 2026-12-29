-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Opportunities - Sections (Module 86)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(8601, 86, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(8602, 86, 'parties', 'Parties & Partners', 'bi bi-building', 20, 0, 1, 1, 1, 1),
(8603, 86, 'dates', 'Sales Dates', 'bi bi-calendar-range', 30, 0, 1, 1, 1, 1),
(8604, 86, 'scope', 'Description & Notes', 'bi bi-card-text', 40, 0, 1, 1, 1, 1),
(8605, 86, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

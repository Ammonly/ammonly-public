-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Projects - Sections (Modules 75, 76, 77)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
-- Module 75: Projects
(7501, 75, 'basic', 'Project Details', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(7502, 75, 'planning', 'Additional Information', 'bi bi-cash-coin', 20, 0, 1, 1, 1, 1),
(7503, 75, 'description', 'Descriptive Information', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(7504, 75, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1),

-- Module 76: Project Stages
(7601, 76, 'basic', 'Stage Details', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(7602, 76, 'metrics', 'Planning & WBS', 'bi bi-kanban', 20, 0, 1, 1, 1, 1),
(7603, 76, 'description', 'Descriptive Information', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(7604, 76, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1),

-- Module 77: Project Tasks
(7701, 77, 'basic', 'Task Details', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(7702, 77, 'planning', 'Planning & Progress', 'bi bi-calendar-check', 20, 0, 1, 1, 1, 1),
(7703, 77, 'description', 'Descriptive Information', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(7704, 77, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

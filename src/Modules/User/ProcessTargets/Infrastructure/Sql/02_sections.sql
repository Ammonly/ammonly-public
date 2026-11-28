-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/ProcessTargets - Sections (Modules 109 & 2109)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
-- Module 109 (CRM)
(10901, 109, 'basic', 'Target Specification', 'bi bi-flag-fill', 10, 1, 1, 1, 1, 1),
(10902, 109, 'period', 'Period & Ownership Quota', 'bi bi-calendar-range', 20, 0, 1, 1, 1, 1),
(10903, 109, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1),
-- Module 2109 (Helpdesk)
(210901, 2109, 'basic', 'Target Specification', 'bi bi-bullseye', 10, 1, 1, 1, 1, 1),
(210902, 2109, 'period', 'Period & Ownership Quota', 'bi bi-calendar-range', 20, 0, 1, 1, 1, 1),
(210903, 2109, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

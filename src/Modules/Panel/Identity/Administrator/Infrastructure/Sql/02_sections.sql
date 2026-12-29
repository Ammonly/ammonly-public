-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Administrator - Sections (Module 97)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(410, 97, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(411, 97, 'calendar', 'Calendar', 'bi bi-calendar-event', 15, 0, 1, 1, 1, 1),
(412, 97, 'system', 'System Information', 'bi bi-gear', 20, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `label` = VALUES(`label`), `is_active` = 1;

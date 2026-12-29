-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Notifications - Sections (Module 1050)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(105001, 1050, 'general', 'Notification Details', 'bi bi-bell', 10, 1, 1, 1, 1, 1),
(105003, 1050, 'schedule', 'Schedule & Visibility', 'bi bi-calendar-check', 20, 0, 1, 1, 1, 1),
(105002, 1050, 'system', 'System Information', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

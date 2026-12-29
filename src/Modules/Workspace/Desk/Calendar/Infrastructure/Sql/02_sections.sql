-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Calendar - Sections (Module 84)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(8401, 84, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(8402, 84, 'attendees', 'Guests & Attendees', 'bi bi-people', 20, 0, 1, 1, 1, 1),
(8403, 84, 'recurrence', 'Recurrence', 'bi bi-arrow-repeat', 30, 0, 1, 1, 1, 1),
(8404, 84, 'dav', 'DAV Synchronization', 'bi bi-cloud-arrow-down', 40, 0, 1, 1, 1, 1),
(8405, 84, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

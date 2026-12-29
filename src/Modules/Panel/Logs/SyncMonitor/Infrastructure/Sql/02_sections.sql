-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/SyncMonitor - Sections (Module 1062)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(106201, 1062, 'basic', 'API Operation', 'bi bi-activity', 10, 1, 1, 1, 1, 1),
(106202, 1062, 'payloads', 'Communication & Diff', 'bi bi-code-slash', 20, 0, 1, 1, 1, 1),
(106203, 1062, 'system', 'Metadata', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

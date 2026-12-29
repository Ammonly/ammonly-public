-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/SyncProfiles - Sections (Module 1061)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(106101, 1061, 'basic', 'Basic Information', 'bi bi-sliders', 10, 1, 1, 1, 1, 1),
(106102, 1061, 'strategy', 'Sync Strategy', 'bi bi-arrow-repeat', 20, 0, 1, 1, 1, 1),
(106103, 1061, 'system', 'System Information', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

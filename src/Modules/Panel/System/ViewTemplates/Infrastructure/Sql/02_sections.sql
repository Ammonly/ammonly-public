-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/ViewTemplates - Sections (Module 1080)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(108001, 1080, 'general', 'View Template Parameters',
 'bi bi-layout-text-window-reverse', 10, 1, 1, 1, 1, 1),
(108002, 1080, 'wysiwyg_builder', 'Layout & Content Builder (WYSIWYG + Widgets)',
 'bi bi-code-square', 20, 0, 1, 1, 1, 1),
(108003, 1080, 'system', 'System Information', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

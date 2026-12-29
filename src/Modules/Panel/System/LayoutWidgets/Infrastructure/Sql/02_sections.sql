-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LayoutWidgets - Sections (Module 1081)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(108101, 1081, 'general', 'Basic Information',
 'bi bi-plug', 10, 1, 1, 1, 1, 1),
(108104, 1081, 'placement_visibility', 'Placement & Visibility',
 'bi bi-eye', 20, 0, 1, 1, 1, 1),
(108105, 1081, 'appearance_styling', 'Appearance & Styling',
 'bi bi-palette', 30, 0, 1, 1, 1, 1),
(108102, 1081, 'content_params', 'Content & Parameters',
 'bi bi-code-square', 40, 0, 1, 1, 1, 1),
(108106, 1081, 'technical', 'Technical Configuration',
 'bi bi-cpu', 50, 0, 1, 1, 1, 1),
(108103, 1081, 'system', 'System Information',
 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_default` = VALUES(`is_default`),
    `is_active` = 1;

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Categories - Sections (Module 94)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(9401, 94, 'basic', 'Category Details', 'bi bi-diagram-3', 10, 1, 1, 1, 1, 1),
(9405, 94, 'media', 'Images & Media', 'bi bi-image', 15, 0, 1, 1, 1, 1),
(9402, 94, 'structure', 'Display Options & Layout', 'bi bi-layout-text-window-reverse', 20, 0, 1, 1, 1, 1),
(9403, 94, 'seo', 'SEO & Language', 'bi bi-search', 30, 0, 1, 1, 1, 1),
(9404, 94, 'system', 'Publishing & System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

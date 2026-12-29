-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Pages - Sections (Module 128)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(12801, 128, 'basic', 'Article Content', 'bi bi-file-earmark-richtext', 10, 1, 1, 1, 1, 1),
(12805, 128, 'images_media', 'Images & Media', 'bi bi-image', 15, 0, 1, 1, 1, 1),
(12802, 128, 'structure', 'Display Options & Layout', 'bi bi-layout-text-window-reverse', 20, 0, 1, 1, 1, 1),
(12803, 128, 'seo', 'SEO, Schema.org & Language', 'bi bi-search', 30, 0, 1, 1, 1, 1),
(12806, 128, 'publishing', 'Publishing & Schedule', 'bi bi-calendar-check', 35, 0, 1, 1, 1, 1),
(12804, 128, 'system', 'System Information', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

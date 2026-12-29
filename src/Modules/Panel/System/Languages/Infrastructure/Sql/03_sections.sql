-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Module: Admin/Languages - Sections (Module 17)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(1701, 17, 'general', 'Language & Package Parameters', 'bi bi-translate', 10, 1, 1, 1, 1, 1),
(1702, 17, 'system', 'System Information', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active`  = 1;

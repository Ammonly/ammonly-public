-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Documents - Sections (Module 2079)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(20791, 2079, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(20792, 2079, 'description', 'Description', 'bi bi-file-text', 20, 0, 1, 1, 1, 1),
(20793, 2079, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

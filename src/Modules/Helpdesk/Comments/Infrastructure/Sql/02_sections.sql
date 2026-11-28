-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Comments - Sections (Module 2085)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(20851, 2085, 'basic', 'Basic Information', 'bi bi-chat-left-text', 10, 1, 1, 1, 1, 1),
(20852, 2085, 'relations', 'Business Relations', 'bi bi-diagram-3', 20, 0, 1, 1, 1, 1),
(20853, 2085, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

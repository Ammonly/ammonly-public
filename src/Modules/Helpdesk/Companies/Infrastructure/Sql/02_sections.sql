-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Companies - Sections (Module 2039)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(20391, 2039, 'basic', 'Basic Information', 'bi bi-building', 10, 1, 1, 1, 1, 1),
(20392, 2039, 'contact_info', 'Contact Details', 'bi bi-telephone', 20, 0, 1, 1, 1, 1),
(20393, 2039, 'address_info', 'Address', 'bi bi-geo-alt', 30, 0, 1, 1, 1, 1),
(20394, 2039, 'description', 'Description & Notes', 'bi bi-card-text', 40, 0, 1, 1, 1, 1),
(20395, 2039, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

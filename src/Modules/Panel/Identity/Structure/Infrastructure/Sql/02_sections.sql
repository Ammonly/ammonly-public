-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Structure - Sections (Module 82)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(8201, 82, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(8202, 82, 'contact_info', 'Contact Details', 'bi bi-telephone', 20, 0, 1, 1, 1, 1),
(8203, 82, 'address_info', 'Address Details', 'bi bi-geo-alt', 30, 0, 1, 1, 1, 1),
(8205, 82, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

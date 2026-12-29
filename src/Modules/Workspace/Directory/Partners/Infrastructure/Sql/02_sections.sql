-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Partners - Sections (Module 40)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(4001, 40, 'basic', 'Basic', 'bi bi-people', 10, 1, 1, 1, 1, 1),
(4002, 40, 'contact_info', 'Contact Details', 'bi bi-telephone', 20, 0, 1, 1, 1, 1),
(4003, 40, 'address_info', 'Address Details', 'bi bi-geo-alt', 30, 0, 1, 1, 1, 1),
(4004, 40, 'description', 'Description', 'bi bi-card-text', 40, 0, 1, 1, 1, 1),
(4005, 40, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

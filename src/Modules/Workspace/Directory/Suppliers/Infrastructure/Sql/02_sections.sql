-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Suppliers - Sections (Module 96)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(9601, 96, 'basic', 'Basic Information', 'bi bi-truck', 10, 1, 1, 1, 1, 1),
(9602, 96, 'contact_info', 'Contact Details', 'bi bi-telephone', 20, 0, 1, 1, 1, 1),
(9603, 96, 'shop_sharing', 'Storefront Visibility', 'bi bi-shop', 30, 0, 1, 1, 1, 1),
(9604, 96, 'description', 'Description & Presentation', 'bi bi-card-text', 40, 0, 1, 1, 1, 1),
(9605, 96, 'system', 'System Information', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

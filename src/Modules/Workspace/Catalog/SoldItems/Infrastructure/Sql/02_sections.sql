-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/SoldItems - Sections (Module 92: Sold Items)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(9201, 92, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(9202, 92, 'media', 'Images & Media', 'bi bi-images', 20, 0, 1, 1, 1, 1),
(9203, 92, 'description', 'Description', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(9204, 92, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

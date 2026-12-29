-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Digitals - Sections (Module 99: Digitals)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
-- Module 99: Digitals
(9901, 99, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(9902, 99, 'dates', 'Sales Dates', 'bi bi-calendar-range', 20, 0, 1, 1, 1, 1),
(9903, 99, 'inventory', 'Identification Data', 'bi bi-upc-scan', 30, 0, 1, 1, 1, 1),
(9904, 99, 'media', 'Images & Media', 'bi bi-images', 40, 0, 1, 1, 1, 1),
(9905, 99, 'description', 'Description', 'bi bi-card-text', 50, 0, 1, 1, 1, 1),
(9906, 99, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

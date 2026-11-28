-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Products - Sections (Modules 90, 91)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
-- Module 90: Products
(9001, 90, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(9002, 90, 'dates', 'Sales Dates', 'bi bi-calendar-range', 20, 0, 1, 1, 1, 1),
(9003, 90, 'inventory', 'Identification Data', 'bi bi-upc-scan', 30, 0, 1, 1, 1, 1),
(9007, 90, 'logistics', 'Weight & Dimensions', 'bi bi-rulers', 35, 0, 1, 1, 1, 1),
(9004, 90, 'media', 'Images & Media', 'bi bi-images', 40, 0, 1, 1, 1, 1),
(9005, 90, 'description', 'Description', 'bi bi-card-text', 50, 0, 1, 1, 1, 1),
(9006, 90, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1),

-- Module 91: Services
(9101, 91, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(9102, 91, 'dates', 'Execution Dates', 'bi bi-calendar-range', 20, 0, 1, 1, 1, 1),
(9103, 91, 'inventory', 'Inventory Data', 'bi bi-upc-scan', 30, 0, 1, 1, 1, 1),
(9104, 91, 'media', 'Images & Media', 'bi bi-images', 40, 0, 1, 1, 1, 1),
(9105, 91, 'description', 'Description', 'bi bi-card-text', 50, 0, 1, 1, 1, 1),
(9106, 91, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

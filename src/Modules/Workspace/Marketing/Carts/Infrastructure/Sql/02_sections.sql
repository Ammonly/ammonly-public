-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Carts - Sections (Module 103)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(10301, 103, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(10302, 103, 'customer', 'Customer & Links', 'bi bi-person-badge', 20, 1, 1, 1, 1, 1),
(10303, 103, 'pricing', 'Prices & Currencies', 'bi bi-currency-exchange', 30, 0, 1, 1, 1, 1),
(10304, 103, 'summary', 'Financial Summary', 'bi bi-calculator', 40, 1, 1, 1, 1, 1),
(10305, 103, 'recovery', 'Activity & Recovery', 'bi bi-clock-history', 50, 0, 1, 1, 1, 1),
(10306, 103, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

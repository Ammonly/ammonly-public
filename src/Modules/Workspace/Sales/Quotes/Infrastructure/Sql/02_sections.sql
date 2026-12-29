-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(6601, 66, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(6602, 66, 'parties', 'Parties & Partners', 'bi bi-building', 20, 0, 1, 1, 1, 1),
(6603, 66, 'pricing', 'Prices & Currencies', 'bi bi-currency-dollar', 30, 0, 1, 1, 1, 1),
(6604, 66, 'summary', 'Financial Summary', 'bi bi-calculator', 40, 0, 1, 1, 1, 1),
(6605, 66, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

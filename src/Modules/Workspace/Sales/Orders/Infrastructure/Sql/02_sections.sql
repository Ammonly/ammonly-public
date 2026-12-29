-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(6901, 69, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(6902, 69, 'parties', 'Parties & Partners', 'bi bi-building', 20, 0, 1, 1, 1, 1),
(6903, 69, 'delivery', 'Delivery & Fulfillment', 'bi bi-truck', 30, 0, 1, 1, 1, 1),
(6904, 69, 'pricing', 'Prices & Currencies', 'bi bi-currency-dollar', 40, 0, 1, 1, 1, 1),
(6905, 69, 'summary', 'Financial Summary', 'bi bi-calculator', 50, 0, 1, 1, 1, 1),
(6906, 69, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

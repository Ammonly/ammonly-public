-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(14101, 141, 'basic', 'Invoice Summary', 'bi bi-receipt-cutoff', 10, 1, 1, 1, 1, 1),
(14102, 141, 'financials', 'Amounts & KSeF', 'bi bi-cash-coin', 20, 0, 1, 1, 1, 1),
(14103, 141, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = VALUES(`is_active`);

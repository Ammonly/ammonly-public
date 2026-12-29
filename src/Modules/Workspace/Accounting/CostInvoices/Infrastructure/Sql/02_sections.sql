-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(7201, 72, 'basic', 'Invoice & Supplier Details', 'bi bi-file-earmark-arrow-down', 10, 1, 1, 1, 1, 1),
(7202, 72, 'financials', 'Amounts, VAT & Payment', 'bi bi-calculator', 20, 0, 1, 1, 1, 1),
(7203, 72, 'ksef_xml', 'KSeF Metadata & Visualization', 'bi bi-code-slash', 30, 0, 1, 1, 1, 1),
(7204, 72, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = VALUES(`is_active`);

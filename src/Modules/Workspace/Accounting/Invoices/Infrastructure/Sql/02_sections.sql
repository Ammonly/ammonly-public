-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(7001, 70, 'header', 'Invoice & Dates', 'bi bi-receipt-cutoff', 10, 1, 1, 1, 1, 1),
(7002, 70, 'parties', 'Parties & Source Documents', 'bi bi-building', 20, 0, 1, 1, 1, 1),
(7003, 70, 'references', 'Order Links, Advances & Corrections', 'bi bi-link-45deg', 30, 0, 0, 1, 1, 1),
(7004, 70, 'pricing', 'Currency & Calculation Mode', 'bi bi-currency-exchange', 40, 0, 0, 1, 1, 1),
(7005, 70, 'summary', 'Totals from Line Items', 'bi bi-calculator', 50, 0, 1, 1, 1, 1),
(7006, 70, 'annotations', 'Tax Annotations & Margin (FA(3))', 'bi bi-shield-check', 60, 0, 0, 1, 1, 1),
(7007, 70, 'payment', 'Payment & KSeF', 'bi bi-credit-card-2-front', 70, 0, 1, 1, 1, 1),
(7008, 70, 'descriptions', 'Footer, Registries & Attachments', 'bi bi-card-text', 80, 0, 0, 1, 1, 1),
(7009, 70, 'ksef', 'KSeF 2.0, UPO & Invoice Visualization', 'bi bi-qr-code-scan', 85, 0, 0, 1, 1, 1),
(7010, 70, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = VALUES(`is_active`);

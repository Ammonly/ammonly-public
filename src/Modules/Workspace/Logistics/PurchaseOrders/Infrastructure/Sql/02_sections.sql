-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(15801, 158, 'basic', 'Basic Information', 'bi bi-bag-plus', 10, 1, 1, 1, 1, 1),
(15802, 158, 'parties', 'Supplier & Delivery Warehouse', 'bi bi-boxes', 20, 1, 1, 1, 1, 1),
(15803, 158, 'financial', 'Financial Summary', 'bi bi-calculator', 30, 1, 1, 1, 1, 1),
(15804, 158, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`);

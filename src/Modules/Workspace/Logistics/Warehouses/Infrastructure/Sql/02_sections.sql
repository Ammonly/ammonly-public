-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(15001, 150, 'basic', 'Basic', 'bi bi-boxes', 10, 1, 1, 1, 1, 1),
(15002, 150, 'address_info', 'Contact & Address', 'bi bi-geo-alt', 20, 0, 1, 1, 1, 1),
(15003, 150, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = VALUES(`is_active`);

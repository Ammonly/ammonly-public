-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(127001, 127, 'contact_details', 'Contact Details', 'bi bi-person-vcard', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;

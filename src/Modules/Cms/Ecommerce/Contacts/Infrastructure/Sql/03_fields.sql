-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
(127, 'first_name', 'scnt.first_name', 'First Name', 1001,
 1, 1, 1, 0, 0, 0, 10, 127001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(127, 'last_name', 'scnt.last_name', 'Last Name', 1001,
 1, 1, 1, 0, 0, 0, 20, 127001, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"is_link":true}', NULL, NULL, NULL, 1, 1, 1),
(127, 'email', 'scnt.email', 'Email', 1003,
 1, 1, 1, 0, 0, 0, 30, 127001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(127, 'phone', 'scnt.phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 40, 127001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(127, 'country_code', 'scnt.country_code', 'Country', 6016,
 1, 1, 0, 0, 0, 0, 45, 127001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(127, 'id', 'scnt.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 127001, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(127, 'special_access', 'scnt.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 127001, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id` = VALUES(`uitype_id`),
    `section_id` = VALUES(`section_id`),
    `sort_order` = VALUES(`sort_order`);

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Parameters (#8): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(8, 'id', 's.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 801, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1,
 1, 1),
(8, 'category', 's.category', 'Category', 6001, 1, 1, 1, 0, 1, 1, 20, 801, 6, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(8, 'setting_key', 's.setting_key', 'Key', 1001, 1, 1, 1, 1, 1, 1, 30, 801, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(8, 'setting_value', 's.setting_value', 'Value', 1002, 0, 0, 0, 0, 0, 0, 40, 801, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"secret_key_field":"setting_key"}', NULL, NULL, NULL, 1, 1, 1),
(8, 'description', 's.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 50, 801, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(8, 'used_by', 's.used_by', 'Used By', 1001, 0, 0, 0, 0, 1, 1, 55, 801, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(8, 'special_access', 's.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 801, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(8, 'created_at', 's.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 803, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(8, 'owner', 's.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 803, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Tags (#25): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(25, 'id', 'tg.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 2501, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(25, 'module_id', 'tg.module_id', 'Module', 7003, 1, 1, 1, 0, 0, 0, 20, 2501, NULL, 'system_modules',
 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(25, 'name', 'tg.name', 'Machine Name', 1001, 1, 1, 1, 0, 0, 0, 30, 2501, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'e.g. companies_tags', 1, 1, 1),
(25, 'label', 'tg.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 40, 2501, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, 'e.g. Company Tags', 1, 1, 1),
(25, 'description', 'tg.description', 'Description', 1002, 0, 1, 0, 0, 0, 0, 50, 2501, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(25, 'is_system', 'tg.is_system', 'System', 5001, 1, 1, 0, 0, 1, 1, 70, 2501, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, '0', NULL, 1, 1, 1),
(25, 'special_access', 'tg.special_access', 'Access', 6010, 1, 1, 0, 0, 1, 1, 960, 2501, 80, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(25, 'created_at', 'tg.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 2503, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(25, 'owner', 'tg.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 2503, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

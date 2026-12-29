-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Picklists (#19): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(19, 'id', 'pk.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 1901, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(19, 'module_id', 'pk.module_id', 'Module', 7003, 1, 1, 1, 0, 0, 0, 20, 1901, NULL, 'system_modules',
 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(19, 'name', 'pk.name', 'Machine Name', 1001, 1, 1, 1, 0, 0, 0, 30, 1901, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'e.g. lead_status', 1, 1, 1),
(19, 'label', 'pk.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 40, 1901, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, 'e.g. Lead Status', 1, 1, 1),
(19, 'description', 'pk.description', 'Description', 1002, 0, 1, 0, 0, 0, 0, 50, 1901, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(19, 'is_active', 'pk.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 60, 1901, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, '1', NULL, 1, 1, 1),
(19, 'is_system', 'pk.is_system', 'System', 5001, 1, 1, 0, 0, 1, 1, 70, 1901, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, '0', NULL, 1, 1, 1),
(19, 'special_access', 'pk.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 1901, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(19, 'created_at', 'pk.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 1903, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(19, 'owner', 'pk.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 1903, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

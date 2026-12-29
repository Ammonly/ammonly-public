-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Sections (#37): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(37, 'id', 'sec.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 3701, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(37, 'module_id', 'sec.module_id', 'Module', 7003, 1, 1, 1, 0, 0, 0, 20, 3701, NULL, 'system_modules',
 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(37, 'name', 'sec.name', 'Machine Name', 1001, 1, 1, 1, 0, 0, 0, 30, 3701, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'e.g. basic', 1, 1, 1),
(37, 'label', 'sec.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 40, 3701, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, 'e.g. Basic', 1, 1, 1),
(37, 'icon_class', 'sec.icon_class', 'Icon Class', 6002, 0, 1, 0, 0, 0, 0, 50, 3701, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'bi bi-info-circle', 'e.g. bi bi-info-circle', 1, 1, 1),
(37, 'sort_order', 'sec.sort_order', 'Sort Order', 2001, 1, 1, 0, 0, 0, 0, 60, 3701, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '10', '10', 1, 1, 1),
(37, 'is_default', 'sec.is_default', 'Default Tab', 5001, 1, 1, 0, 0, 0, 0, 70, 3701, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(37, 'is_active', 'sec.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 80, 3701, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(37, 'is_system', 'sec.is_system', 'System', 5001, 1, 1, 0, 0, 1, 1, 90, 3701, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(37, 'special_access', 'sec.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 3701, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(37, 'created_at', 'sec.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 3703, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(37, 'owner', 'sec.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 3703, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

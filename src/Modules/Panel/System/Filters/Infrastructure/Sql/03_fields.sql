-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Filters - List (#11): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(11, 'id', 'flt.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 1101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(11, 'module_id', 'flt.module_id', 'Module', 7003, 1, 1, 1, 0, 0, 0, 20, 1101, NULL, 'system_modules',
 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(11, 'name', 'flt.name', 'Name', 1001, 1, 1, 1, 0, 0, 0, 30, 1101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(11, 'label', 'flt.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 40, 1101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(11, 'visible_fields', 'flt.visible_fields', 'Visible Fields', 6003, 0, 0, 1, 0, 0, 0, 45, 1101, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(11, 'default_sort', 'flt.default_sort', 'Default Sort', 6004, 0, 0, 0, 0, 0, 0, 50, 1101, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(11, 'default_order', 'flt.default_order', 'Default Order', 6001, 0, 0, 0, 0, 0, 0, 60, 1101, 7, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(11, 'per_page', 'flt.per_page', 'Per Page', 6001, 0, 0, 0, 0, 0, 0, 70, 1101, 175, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, '20', NULL, 1, 1, 1),
(11, 'is_default', 'flt.is_default', 'Default', 5001, 0, 1, 0, 0, 0, 0, 80, 1101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(11, 'scope', 'flt.scope', 'Scope', 6001, 1, 1, 1, 0, 0, 0, 82, 1101, 3, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 'private', NULL, 1, 1, 1),
(11, 'is_system', 'flt.is_system', 'System', 5001, 1, 1, 0, 0, 0, 1, 84, 1101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(11, 'conditions', 'flt.conditions', 'Conditions', 8002, 0, 0, 0, 0, 0, 0, 86, 1101, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(11, 'special_access', 'flt.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 1101, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(11, 'created_at', 'flt.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 1103, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(11, 'owner', 'flt.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 1103, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

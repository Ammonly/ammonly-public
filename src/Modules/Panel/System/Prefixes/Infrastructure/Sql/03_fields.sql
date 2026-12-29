-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Prefixes (#34): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(34, 'id', 'prf.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 3401, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(34, 'module_id', 'prf.module_id', 'Module', 7003, 1, 1, 1, 0, 0, 0, 20, 3401, NULL, 'system_modules',
 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, 'Select module', 1, 1, 1),
(34, 'field_id', 'prf.field_id', 'Field', 7001, 1, 1, 1, 0, 0, 0, 30, 3401, NULL, 'system_fields',
 't1_core_field_records', 'id', 'label', NULL, NULL, NULL, NULL, 'Select field', 1, 1, 1),
(34, 'name', 'prf.name', 'Name', 1001, 1, 1, 1, 0, 0, 0, 40, 3401, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'e.g. Administrator Code', 1, 1, 1),
(34, 'prefix', 'prf.prefix', 'Prefix', 1001, 1, 1, 0, 0, 0, 0, 50, 3401, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'e.g. ADM-', 1, 1, 1),
(34, 'postfix', 'prf.postfix', 'Postfix', 1001, 1, 1, 0, 0, 0, 0, 60, 3401, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'e.g. /PL', 1, 1, 1),
(34, 'pattern', 'prf.pattern', 'Pattern', 1001, 1, 1, 0, 0, 0, 0, 70, 3401, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'e.g. {PREFIX}{YYYY}{NUMBER}{POSTFIX}', 1, 1, 1),
(34, 'leading_zeros', 'prf.leading_zeros', 'Leading Zeros', 2001, 1, 1, 0, 0, 0, 0, 80, 3401, NULL, NULL, NULL, NULL,
 NULL, NULL, '{"min":0,"max":10,"step":1}', NULL, '0', NULL, 1, 1, 1),
(34, 'start_number', 'prf.start_number', 'Start Number', 2001, 1, 1, 1, 0, 0, 0, 90, 3401, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', '1', 1, 1, 1),
(34, 'current_number', 'prf.current_number', 'Next Number', 2001, 1, 1, 1, 0, 0, 0, 100, 3401, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', '1', 1, 1, 1),
(34, 'reset_frequency', 'prf.reset_frequency', 'Reset Frequency', 6001, 1, 1, 1, 0, 0, 0, 110, 3401, 174, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'never', NULL, 1, 1, 1),
(34, 'is_active', 'prf.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 120, 3401, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(34, 'description', 'prf.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 130, 3401, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(34, 'special_access', 'prf.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 3401, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(34, 'created_at', 'prf.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 3403, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(34, 'owner', 'prf.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 3403, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

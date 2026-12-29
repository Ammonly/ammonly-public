-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Relations 1:M (#24): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(24, 'id', 'rel.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 2401, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(24, 'label', 'rel.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 20, 2401, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, 'e.g. Module Fields', 1, 1, 1),
(24, 'name', 'rel.name', 'Name', 1001, 1, 1, 1, 1, 0, 0, 30, 2401, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'e.g. module_fields', 1, 1, 1),
(24, 'source_module_id', 'rel.source_module_id', 'Source Module', 7003, 1, 1, 1, 0, 0, 0, 40, 2401, NULL,
 'system_modules', 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(24, 'target_module_id', 'rel.target_module_id', 'Target Module', 7003, 1, 1, 1, 0, 0, 0, 50, 2401, NULL,
 'system_modules', 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(24, 'target_field_key', 'rel.target_field_key', 'Target Field Key', 1001, 1, 1, 1, 0, 0, 0, 60, 2401, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. module_id', 1, 1, 1),
(24, 'target_module_ids', 'rel.target_module_ids', 'Allowed Modules (Polymorphic)', 7003, 0, 0, 0, 0, 0, 0, 65, 2401,
 NULL, 'system_modules', 't1_core_module_records', 'id', 'label', NULL, '{"is_multi":true}', NULL, '[]', NULL, 1, 1, 1),
(24, 'relation_type', 'rel.relation_type', 'Relation Type', 6001, 1, 1, 1, 0, 0, 0, 70, 2401, 170, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1:M', NULL, 1, 1, 1),
(24, 'view_scope', 'rel.view_scope', 'Visibility in Views', 6001, 1, 1, 1, 0, 0, 0, 75, 2401, 18, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 'detail', NULL, 1, 1, 1),
(24, 'record_limit', 'rel.record_limit', 'Record Limit', 2001, 1, 0, 1, 0, 0, 0, 78, 2401, NULL, NULL, NULL, NULL,
 NULL, NULL, '{"min":5,"max":200,"step":5}', NULL, '20', NULL, 1, 1, 1),
(24, 'is_active', 'rel.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 80, 2401, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(24, 'sort_order', 'rel.sort_order', 'Sort Order', 2001, 1, 0, 1, 0, 0, 0, 90, 2401, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '10', NULL, 1, 1, 1),
(24, 'visible_fields', 'rel.visible_fields', 'Visible Fields', 6003, 0, 0, 0, 0, 0, 0, 95, 2401, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '[]', NULL, 1, 1, 1),
(24, 'special_access', 'rel.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 2401, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(24, 'created_at', 'rel.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 2403, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(24, 'owner', 'rel.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 2403, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

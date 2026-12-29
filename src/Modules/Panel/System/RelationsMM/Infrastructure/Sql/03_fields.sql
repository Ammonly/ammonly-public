-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Relations M:M (#27): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(27, 'id', 'relmm.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 2701, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(27, 'label', 'relmm.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 20, 2701, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, 'e.g. Tags and categories', 1, 1, 1),
(27, 'name', 'relmm.name', 'Name', 1001, 1, 1, 1, 1, 0, 0, 30, 2701, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'e.g. tags_multi_relation', 1, 1, 1),
(27, 'source_module_ids', 'relmm.source_module_ids', 'Source Modules', 7003, 1, 1, 1, 0, 0, 0, 40, 2701, NULL,
 'system_modules', 't1_core_module_records', 'id', 'label', NULL, '{"uitype_subtype":"multi_module"}', NULL, NULL,
 NULL, 1, 1, 1),
(27, 'target_module_ids', 'relmm.target_module_ids', 'Target Modules', 7003, 1, 1, 1, 0, 0, 0, 50, 2701, NULL,
 'system_modules', 't1_core_module_records', 'id', 'label', NULL, '{"uitype_subtype":"multi_module"}', NULL, NULL,
 NULL, 1, 1, 1),
(27, 'intermediate_table', 'relmm.intermediate_table', 'Intermediate Table', 1001, 0, 1, 1, 0, 0, 0, 60, 2701, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. t2_rel_records_tags', 1, 1, 1),
(27, 'relation_type', 'relmm.relation_type', 'Relation Type', 6001, 1, 1, 1, 0, 0, 0, 70, 2701, 171, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 'M:M', NULL, 1, 1, 1),
(27, 'view_scope', 'relmm.view_scope', 'Visibility in Views', 6001, 1, 1, 1, 0, 0, 0, 75, 2701, 18, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 'detail', NULL, 1, 1, 1),
(27, 'record_limit', 'relmm.record_limit', 'Record Limit', 2001, 1, 0, 1, 0, 0, 0, 78, 2701, NULL, NULL, NULL, NULL,
 NULL, NULL, '{"min":5,"max":200,"step":5}', NULL, '20', NULL, 1, 1, 1),
(27, 'is_active', 'relmm.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 80, 2701, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(27, 'sort_order', 'relmm.sort_order', 'Sort Order', 2001, 1, 0, 1, 0, 0, 0, 90, 2701, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '10', NULL, 1, 1, 1),
(27, 'visible_fields', 'relmm.visible_fields', 'Visible Fields', 6003, 0, 0, 0, 0, 0, 0, 95, 2701, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '[]', NULL, 1, 1, 1),
(27, 'special_access', 'relmm.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 2701, 80, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(27, 'created_at', 'relmm.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 2703, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(27, 'owner', 'relmm.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 2703, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Widgets - Grid (#29): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(29, 'id', 'wdg.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 2901, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(29, 'name', 'wdg.name', 'Code Name', 1001, 1, 1, 1, 1, 0, 0, 20, 2901, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'e.g. custom_sales_kpi', 1, 1, 1),
(29, 'label', 'wdg.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 30, 2901, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(29, 'category', 'wdg.category', 'Category', 6001, 1, 1, 1, 0, 0, 0, 40, 2901, 181, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'table', NULL, 1, 1, 1),
(29, 'handler_class', 'wdg.handler_class', 'Renderer Class', 1001, 1, 1, 0, 0, 0, 0, 50, 2901, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(29, 'default_w', 'wdg.default_w', 'Default Width (1-12)', 2001, 1, 1, 1, 0, 0, 0, 60, 2901, NULL, NULL, NULL, NULL,
 NULL, NULL, '{"min":1,"max":12,"step":1}', NULL, '12', NULL, 1, 1, 1),
(29, 'default_h', 'wdg.default_h', 'Default Height', 2001, 1, 1, 1, 0, 0, 0, 70, 2901, NULL, NULL, NULL, NULL, NULL,
 NULL, '{"min":1,"max":24,"step":1}', NULL, '8', NULL, 1, 1, 1),
(29, 'is_resizable', 'wdg.is_resizable', 'Resizable', 5001, 1, 1, 0, 0, 0, 0, 80, 2901, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(29, 'is_movable', 'wdg.is_movable', 'Movable', 5001, 1, 1, 0, 0, 0, 0, 90, 2901, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(29, 'is_active', 'wdg.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 100, 2901, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(29, 'is_system', 'wdg.is_system', 'System', 5001, 1, 1, 0, 0, 1, 1, 110, 2901, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(29, 'description', 'wdg.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 120, 2901, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(29, 'special_access', 'wdg.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 960, 2901, 80, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(29, 'created_at', 'wdg.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 2903, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(29, 'owner', 'wdg.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 2903, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

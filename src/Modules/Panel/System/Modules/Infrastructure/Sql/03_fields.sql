-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Modules (#1): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(1, 'label', 'm.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 10, 101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(1, 'name', 'm.name', 'Name', 1001, 1, 1, 1, 1, 1, 1, 20, 101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(1, 'type', 'm.type', 'Type', 6001, 1, 1, 1, 0, 1, 1, 30, 101, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(1, 'tier', 'm.tier', 'Level', 6001, 1, 1, 1, 0, 1, 0, 40, 101, 191, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'panel',
 NULL, 1, 1, 1),
(1, 'is_panel_managed', 'm.is_panel_managed', 'Panel Managed', 5001, 1, 1, 0, 0, 0, 0, 48, 101, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(1, 'is_configuration', 'm.is_configuration', 'Configuration Module', 5001, 1, 1, 0, 0, 0, 0, 49, 101, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(1, 'route_url', 'm.route_url', 'Route URL', 1001, 1, 1, 0, 1, 1, 1, 50, 101, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(1, 'icon_class', 'm.icon_class', 'Icon Class', 6002, 0, 0, 0, 0, 0, 0, 60, 101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(1, 'version', 'm.version', 'Version', 1001, 1, 1, 0, 0, 0, 0, 70, 101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(1, 'special_access', 'm.special_access', 'Access', 6010, 1, 1, 0, 0, 1, 0, 80, 101, 80, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(1, 'description', 'm.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 90, 101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(1, 'default_view', 'm.default_view', 'Default View', 6001, 1, 1, 0, 0, 0, 0, 100, 102, 176, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'list', NULL, 1, 1, 1),
(1, 'has_list', 'm.has_list', 'Has List', 5001, 1, 1, 0, 0, 0, 0, 110, 102, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(1, 'has_grid', 'm.has_grid', 'Has Grid', 5001, 1, 1, 0, 0, 0, 0, 120, 102, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(1, 'has_calendar', 'm.has_calendar', 'Has Calendar', 5001, 1, 1, 0, 0, 0, 0, 130, 102, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1, 'has_kanban', 'm.has_kanban', 'Has Kanban', 5001, 1, 1, 0, 0, 0, 0, 140, 102, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(1, 'has_tree', 'm.has_tree', 'Has Tree', 5001, 1, 1, 0, 0, 0, 0, 150, 102, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(1, 'id', 'm.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 200, 103, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(1, 'table_name', 'm.table_name', 'Table Name', 1001, 1, 1, 0, 0, 1, 1, 210, 103, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(1, 'created_at', 'm.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 103, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(1, 'owner', 'm.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 103, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

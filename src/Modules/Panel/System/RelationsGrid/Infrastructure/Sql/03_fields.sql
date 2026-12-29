-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Relations GRID (#30): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(30, 'id', 'relgrid.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 3001, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(30, 'name', 'relgrid.name', 'Code Name', 1001, 1, 1, 1, 1, 0, 0, 20, 3001, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(30, 'label', 'relgrid.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 30, 3001, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(30, 'module_id', 'relgrid.module_id', 'Module', 7003, 1, 1, 1, 0, 0, 0, 40, 3001, NULL, 'system_modules',
 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(30, 'widget_id', 'relgrid.widget_id', 'Widget', 7001, 1, 1, 1, 0, 0, 0, 60, 3001, NULL, 'system_widgets',
 't1_core_widget_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(30, 'pos_x', 'relgrid.pos_x', 'Position X (0-11)', 2001, 1, 1, 1, 0, 0, 0, 70, 3001, NULL, NULL, NULL, NULL, NULL,
 NULL, '{"min":0,"max":11,"step":1}', NULL, '0', NULL, 1, 1, 1),
(30, 'pos_y', 'relgrid.pos_y', 'Position Y', 2001, 1, 1, 1, 0, 0, 0, 80, 3001, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"min":0,"max":100,"step":1}', NULL, '0', NULL, 1, 1, 1),
(30, 'width', 'relgrid.width', 'Width (1-12)', 2001, 1, 1, 1, 0, 0, 0, 90, 3001, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"min":1,"max":12,"step":1}', NULL, '12', NULL, 1, 1, 1),
(30, 'height', 'relgrid.height', 'Height', 2001, 1, 1, 1, 0, 0, 0, 100, 3001, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"min":1,"max":24,"step":1}', NULL, '8', NULL, 1, 1, 1),
(30, 'is_locked', 'relgrid.is_locked', 'Blocked', 5001, 1, 1, 0, 0, 0, 0, 110, 3001, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(30, 'is_active', 'relgrid.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 120, 3001, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(30, 'sort_order', 'relgrid.sort_order', 'Sort Order', 2001, 1, 1, 0, 0, 0, 0, 130, 3001, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '10', NULL, 1, 1, 1),
(30, 'is_private', 'relgrid.is_private', 'Private to Owner', 5001, 1, 1, 0, 0, 0, 0, 140, 3001, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(30, 'is_shared', 'relgrid.is_shared', 'Shared Placement', 5001, 1, 1, 0, 0, 0, 0, 150, 3001, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(30, 'owner', 'relgrid.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 940, 3001, NULL, 'system_users',
 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(30, 'special_access', 'relgrid.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 3001, 80, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(30, 'created_at', 'relgrid.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 3003, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

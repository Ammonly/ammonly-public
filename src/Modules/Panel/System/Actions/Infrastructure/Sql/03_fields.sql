-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Actions (#52): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(52, 'id', 'act.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 5201, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(52, 'label', 'act.label', 'Action Name', 1001, 1, 1, 1, 0, 0, 0, 20, 5201, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(52, 'name', 'act.name', 'Technical Key', 1001, 1, 1, 1, 1, 0, 0, 30, 5201, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(52, 'module_id', 'act.module_id', 'Target Module', 7003, 1, 1, 0, 0, 0, 0, 40, 5201, NULL, 'system_modules',
 't1_core_module_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(52, 'target_module_ids', 'act.target_module_ids', 'Target Modules', 7003, 0, 0, 0, 0, 0, 0, 45, 5201, NULL,
 'system_modules', 't1_core_module_records', 'id', 'label', NULL, '{"is_multi":true}', NULL, '[]', NULL, 1, 1, 1),
(52, 'category', 'act.category', 'Category', 6001, 1, 1, 1, 0, 0, 0, 50, 5201, 150, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'grid_bulk', NULL, 1, 1, 1),
(52, 'target_type', 'act.target_type', 'Impact Scope', 6001, 1, 1, 1, 0, 0, 0, 60, 5201, 151, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'bulk', NULL, 1, 1, 1),
(52, 'handler_key', 'act.handler_key', 'Handler Key', 1001, 1, 1, 1, 0, 0, 0, 70, 5201, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(52, 'icon_class', 'act.icon_class', 'Icon', 6002, 0, 0, 0, 0, 0, 0, 80, 5201, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'bi bi-lightning', NULL, 1, 1, 1),
(52, 'button_class', 'act.button_class', 'Button Style', 6001, 1, 0, 0, 0, 0, 0, 90, 5201, 180, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'btn-outline-secondary', NULL, 1, 1, 1),
(52, 'confirmation_required', 'act.confirmation_required', 'Requires Confirmation', 5001, 1, 1, 0, 0, 0, 0, 100, 5201,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(52, 'confirmation_message', 'act.confirmation_message', 'Confirmation Message', 1001, 0, 0, 0, 0, 0, 0, 110, 5201,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(52, 'sort_order', 'act.sort_order', 'Sort Order', 2001, 1, 1, 0, 0, 0, 0, 120, 5201, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '10', NULL, 1, 1, 1),
(52, 'is_active', 'act.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 130, 5201, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(52, 'special_access', 'act.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 140, 5201, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(52, 'created_at', 'act.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 5203, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(52, 'owner', 'act.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 5203, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

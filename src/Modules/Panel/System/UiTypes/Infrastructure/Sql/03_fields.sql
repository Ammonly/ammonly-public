-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module UiTypes (#3): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(3, 'id', 'u.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 301, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1,
 1, 1),
(3, 'label', 'u.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 20, 301, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(3, 'name', 'u.name', 'Name', 1001, 1, 1, 1, 1, 1, 1, 30, 301, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(3, 'category', 'u.category', 'Category', 6001, 1, 1, 1, 0, 1, 1, 40, 301, 5, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(3, 'db_type', 'u.db_type', 'DB Type', 1001, 1, 1, 0, 0, 1, 1, 50, 301, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(3, 'example', 'u.example', 'Example', 1001, 0, 0, 0, 0, 0, 0, 60, 301, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(3, 'validation_path', 'u.validation_path', 'Validation Path', 1001, 0, 0, 0, 0, 1, 1, 65, 301, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(3, 'form_render_path', 'u.form_render_path', 'Form Render Path', 1001, 0, 0, 0, 0, 1, 1, 66, 301, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(3, 'search_render_path', 'u.search_render_path', 'Search Render Path', 1001, 0, 0, 0, 0, 1, 1, 67, 301, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(3, 'description', 'u.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 70, 301, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(3, 'special_access', 'u.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 301, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(3, 'created_at', 'u.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 303, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(3, 'owner', 'u.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 303, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);

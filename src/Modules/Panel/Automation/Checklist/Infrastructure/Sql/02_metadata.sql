-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Checklist (#108) - Metadata, Picklists, Sections & Filters
-- ============================================================================

-- 1. Register Module in t1_core_module_records
INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `has_tree`, `default_view`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `created_by`, `owner`)
VALUES
(108, 'crud', 'checklist', 'Checklist', '/automation/checklist',
 '/api/v1/engine/checklist/list', 'bi bi-list-check', '1.0.0', 1, 1, 0, 1, 'tree',
 'Universal stage-based checklist and process supervision engine',
 't1_mod_checklist_records', 'chk', 'id', '[1]', 1, 'panel', 'panel.checklist', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `has_list` = VALUES(`has_list`),
 `has_grid` = VALUES(`has_grid`),
 `has_tree` = VALUES(`has_tree`),
 `default_view` = VALUES(`default_view`),
 `table_name` = VALUES(`table_name`),
 `allowed_hosts` = VALUES(`allowed_hosts`),
 `tier_id` = VALUES(`tier_id`),
 `tier` = VALUES(`tier`),
 `system_key` = VALUES(`system_key`),
 `is_panel_managed` = VALUES(`is_panel_managed`),
 `route_url` = VALUES(`route_url`);

-- 2. Picklist for Checklist Enforcement Mode
INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(168, 108, 'checklist_enforcement_mode', 'Enforcement Mode', 'Stage advancement requirement policy', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(16801, 168, 'optional',     'Optional',             10, 'secondary', 'bi bi-circle',              1, 1, 1, 1),
(16802, 168, 'soft_warning', 'Warning on Stage',     20, 'warning',   'bi bi-exclamation-triangle', 0, 1, 1, 1),
(16803, 168, 'hard_block',   'Required for Stage',   30, 'danger',    'bi bi-shield-lock-fill',    0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 3. Sections for Module 108
INSERT INTO `t1_core_section_records`
(`module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(108, 'basic',      'Basic',                 'bi bi-list-check',  10, 1, 1, 0, 1, 1),
(108, 'rules',      'Dependencies & Rules',  'bi bi-sliders2',    20, 1, 1, 0, 1, 1),
(108, 'system',     'System',                'bi bi-gear',        30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `sort_order` = VALUES(`sort_order`),
 `icon_class` = VALUES(`icon_class`);

-- 4. Fields for Module 108
INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(108, 'id', 'chk.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'task_code', 'chk.task_code', 'Task Code', 1001, 1, 1, 1, 1, 0, 0, 20, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'OPP_STAGE1_01', 1, 1),
(108, 'name', 'chk.name', 'Name', 1001, 1, 1, 1, 0, 0, 0, 30, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'target_module', 'chk.target_module', 'Target Module', 7003, 1, 1, 1, 0, 0, 0, 40, NULL,
 'system_modules', 't1_core_module_records', 'name', 'label', NULL, NULL, NULL, 'opportunities', NULL, 1, 1),
(108, 'stage_field', 'chk.stage_field', 'Stage Field', 1001, 1, 1, 1, 0, 0, 0, 50, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'opportunity_status', NULL, 1, 1),
(108, 'stage_value', 'chk.stage_value', 'Stage Value', 1001, 1, 1, 1, 0, 0, 0, 60, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'verification', NULL, 1, 1),
(108, 'enforcement_mode', 'chk.enforcement_mode', 'Enforcement Mode', 6001, 1, 1, 1, 0, 0, 0, 70, 168,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'optional', NULL, 1, 1),
(108, 'weight', 'chk.weight', 'Weight', 2001, 1, 1, 0, 0, 0, 0, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '10', NULL, 1, 1),
(108, 'sort_order', 'chk.sort_order', 'Sort Order', 2001, 1, 1, 0, 0, 0, 0, 90, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '10', NULL, 1, 1),
(108, 'is_active', 'chk.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 100, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1),
(108, 'parent_id', 'chk.parent_id', 'Parent Item', 7001, 0, 1, 0, 0, 0, 0, 110, NULL,
 'checklist', 't1_mod_checklist_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'depends_on_id', 'chk.depends_on_id', 'Depends On Item', 7001, 0, 1, 0, 0, 0, 0, 120, NULL,
 'checklist', 't1_mod_checklist_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'hint_text', 'chk.hint_text', 'Hint', 1002, 0, 0, 0, 0, 0, 0, 130, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'stage_hint_text', 'chk.stage_hint_text', 'Stage Hint', 1002, 0, 0, 0, 0, 0, 0, 140, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'visibility_conditions', 'chk.visibility_conditions', 'Visibility Conditions', 8002, 0, 0, 0, 0, 0, 0, 150, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'completion_conditions', 'chk.completion_conditions', 'Completion Conditions', 8002, 0, 0, 0, 0, 0, 0, 160, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'created_by', 'chk.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 170, NULL,
 'system_users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'owner', 'chk.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 180, NULL,
 'system_users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'co_owners', 'chk.co_owners', 'Co-owners', 7005, 0, 1, 0, 0, 0, 0, 190, NULL,
 'system_users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'created_at', 'chk.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 200, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'updated_at', 'chk.updated_at', 'Updated At', 4002, 1, 1, 0, 0, 1, 1, 210, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(108, 'special_access', 'chk.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 220, 80,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 5. Assign Fields to Sections
UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 108 AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 108 AND f.field_key IN (
    'task_code', 'name', 'target_module', 'stage_field', 'stage_value',
    'enforcement_mode', 'weight', 'sort_order', 'is_active', 'hint_text', 'stage_hint_text'
);

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 108 AND s.name = 'rules'
SET f.section_id = s.id
WHERE f.module_id = 108 AND f.field_key IN (
    'parent_id', 'depends_on_id', 'visibility_conditions', 'completion_conditions'
);

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 108 AND s.name = 'system'
SET f.section_id = s.id
WHERE f.module_id = 108 AND f.field_key IN (
    'id', 'created_by', 'owner', 'co_owners', 'created_at', 'updated_at', 'special_access'
);

-- 6. Default Filter for Module 108
INSERT INTO `t1_core_filter_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(1108, 108, 'all', 'All Checklist Items', 'bi bi-list-check',
 CONCAT('["name","target_module","stage_field","stage_value","enforcement_mode",',
        '"weight","sort_order","is_active","special_access"]'),
 'sort_order', 'ASC', 25, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `visible_fields` = VALUES(`visible_fields`);

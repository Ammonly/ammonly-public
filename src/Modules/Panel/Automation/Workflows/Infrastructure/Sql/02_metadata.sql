-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Automation - Workflows & CRON Metadata
-- ============================================================================
-- Module 65: workflows - User Profile
-- ============================================================================

-- 1. Register Module in t1_core_module_records
INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `has_tree`, `default_view`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `tier`, `is_panel_managed`, `created_by`, `owner`)
VALUES
(65, 'crud', 'workflows', 'Workflows', '/automation/workflows',
 '/api/v1/engine/workflows/list', 'bi bi-diagram-3-fill', '1.0.0', 1, 1, 1, 0, 'list',
 'Advanced automation, business rules, and workflow engine (DAG)',
 't1_mod_workflows_records', 'wf', 'id', '[1]', 'panel', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `has_grid` = VALUES(`has_grid`),
 `has_tree` = VALUES(`has_tree`),
 `default_view` = VALUES(`default_view`),
 `table_name` = VALUES(`table_name`),
 `allowed_hosts` = VALUES(`allowed_hosts`),
 `tier` = VALUES(`tier`),
 `is_panel_managed` = VALUES(`is_panel_managed`),
 `route_url` = VALUES(`route_url`);

-- 2. Picklists for Workflows
INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(155, 65, 'workflow_trigger_type', 'Main Trigger', 'Workflow trigger execution timing', 1, 1, 1, 1),
(156, 65, 'workflow_execution_frequency', 'Frequency', 'Rule execution frequency', 1, 1, 1, 1),
(157, 65, 'workflow_execution_mode', 'Execution Mode', 'Workflow execution mode', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

-- 3. Picklist Values
INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(15501, 155, 'before_create', 'Before Create (Validation/Correction)', 10, 'warning', 'bi bi-shield-check', 0, 1, 1, 1),
(15502, 155, 'after_create',  'After Record Created',                  20, 'success', 'bi bi-plus-circle',  1, 1, 1, 1),
(15503, 155, 'before_update', 'Before Update (Pre-Save Guard)',        30, 'warning', 'bi bi-pencil-square',0, 1, 1, 1),
(15504, 155, 'after_update',  'After Record Updated',                  40, 'primary', 'bi bi-check2-circle',0, 1, 1, 1),
(15505, 155, 'before_delete', 'Before Delete (Delete Guard)',          50, 'danger',  'bi bi-shield-slash', 0, 1, 1, 1),
(15506, 155, 'after_delete',  'After Record Deleted',                  60, 'danger',  'bi bi-trash',        0, 1, 1, 1),
(15507, 155, 'manual',        'Manual User Action (Button)',           70, 'info',    'bi bi-hand-index',   0, 1, 1, 1),
(15508, 155, 'external_hook', 'External Webhook / Click',              80, 'dark',    'bi bi-link-45deg',   0, 1, 1, 1),
(15509, 155, 'imap_scanner',  'Email Scanner (Email-to-Record)',       90, 'secondary','bi bi-envelope',    0, 1, 1, 1),
(15510, 155, 'cron_schedule', 'Recurring Schedule (CRON)',  100, 'secondary', 'bi bi-clock-history', 0, 1, 1, 1),
(15511, 155, 'scheduled',     'Scheduled (Time-Based Scan)', 110, 'secondary', 'bi bi-alarm',        0, 1, 1, 1),
(15601, 156, 'always',        'Every time condition is met',           10, 'primary', 'bi bi-arrow-repeat', 1, 1, 1, 1),
(15602, 156, 'once',          'Only once in record lifetime',          20, 'warning', 'bi bi-1-circle',     0, 1, 1, 1),
(15603, 156, 'on_change',     'Only when condition becomes met',       30, 'info',    'bi bi-shuffle',      0, 1, 1, 1),
(15701, 157, 'disabled',  'Disabled',  10, 'secondary', 'bi bi-slash-circle',     0, 1, 1, 1),
(15702, 157, 'manual',    'Manual',    20, 'info',      'bi bi-hand-index-thumb', 0, 1, 1, 1),
(15703, 157, 'automatic', 'Automatic', 30, 'success',   'bi bi-lightning-charge', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 4. Sections for Module 65
INSERT INTO `t1_core_section_records`
(`module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(65, 'basic',   'Basic',    'bi bi-info-circle', 10, 1, 1, 0, 1, 1),
(65, 'diagram', 'Diagram Data', 'bi bi-diagram-3',   20, 0, 1, 0, 1, 1),
(65, 'system',  'System',     'bi bi-gear',        30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `icon_class` = VALUES(`icon_class`);

-- 5. Fields for Module 65
INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(65,'id',                  'wf.id',                  'ID',                   2001,1,1,0,0,1,1,10,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(65,'name',                'wf.name',                'Name',      1001,1,1,1,0,0,0,20,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(65,'target_module',       'wf.target_module',       'Target Module',       7003,1,1,1,0,0,0,30,NULL,
 'system_modules','t1_core_module_records','name','label',NULL,NULL,NULL,NULL,NULL,1,1),
(65,'trigger_type',        'wf.trigger_type',        'Main Trigger',     6001,1,1,1,0,0,0,40,155,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'after_create',NULL,1,1),
(65,'execution_frequency', 'wf.execution_frequency', 'Frequency',        6001,1,1,1,0,0,0,50,156,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'always',NULL,1,1),
(65,'execution_mode',      'wf.execution_mode',      'Execution Mode',   6001,1,1,1,0,0,0,55,157,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'automatic',NULL,1,1),
(65,'is_active',           'wf.is_active',           'Active',              5001,1,1,0,0,1,1,60,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'1',NULL,1,1),
(65,'total_runs',          'wf.total_runs',          'Total Runs',    2001,1,1,0,0,1,1,70,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'0',NULL,1,1),
(65,'last_run_at',         'wf.last_run_at',         'Last Run',4002,1,1,0,0,1,1,80,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(65,'description',         'wf.description',         'Description',       1002,0,0,0,0,0,0,90,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(65,'created_by',          'wf.created_by',          'Created By',             7004,1,1,0,0,1,1,100,NULL,
 'system_users','t1_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(65,'owner',               'wf.owner',               'Owner',           7004,1,1,0,0,0,0,110,NULL,
 'system_users','t1_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(65,'co_owners',           'wf.co_owners',           'Co-owners',     7005,0,1,0,0,0,0,120,NULL,
 'system_users','t1_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(65,'created_at',          'wf.created_at',          'Created At',      4002,1,1,0,0,1,1,130,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(65,'updated_at',          'wf.updated_at',          'Updated At',     4002,1,1,1,0,1,1,140,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(65, 'special_access', 'wf.special_access',       'Access',       6001,1,1,0,0,1,1,150,80,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,'1',NULL,1,1),
(65,'graph_data',          'wf.graph_data',          'Diagram Data (JSON)', 8002,0,0,0,0,1,1,160,NULL,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 6. Assign Fields to Sections
UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 65 AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 65 AND f.field_key IN (
    'name', 'target_module', 'trigger_type', 'execution_frequency', 'execution_mode', 'is_active',
    'total_runs', 'last_run_at', 'description'
);

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 65 AND s.name = 'diagram'
SET f.section_id = s.id
WHERE f.module_id = 65 AND f.field_key = 'graph_data';

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 65 AND s.name = 'system'
SET f.section_id = s.id
WHERE f.module_id = 65 AND f.field_key IN (
    'id', 'created_by', 'owner', 'co_owners', 'created_at', 'updated_at', 'special_access'
);

-- 7. Register Default Filter in t1_core_filter_records
INSERT INTO `t1_core_filter_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(165, 65, 'all', 'All Workflows', 'bi bi-diagram-3-fill',
 CONCAT('["name","target_module","trigger_type","execution_frequency","execution_mode",',
        '"is_active","total_runs","last_run_at","special_access"]'),
 'name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

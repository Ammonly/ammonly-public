-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - Metadata & Monitoring Grid for Module 270 (account_lockouts)
-- ============================================================================

-- 1. Register / Upgrade Module 270 as Full CRUD + Monitoring Grid
INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`, `api_endpoint`,
 `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `description`, `table_name`,
 `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`)
VALUES
(270, 'crud', 'account_lockouts', 1, 'panel', 'panel.account_lockouts', 1, 'Account Lockouts',
 '/security/lockouts', '/api/v1/engine/account_lockouts/list', 'bi bi-shield-lock', '1.1.0', 1, 1, 1, 'list',
 'Adaptive account lockout incidents, manual locks, and security monitoring dashboard',
 't1_sys_account_lockouts', 'lck', 'id', '[1]', 1, 1)
ON DUPLICATE KEY UPDATE
 `type` = VALUES(`type`),
 `is_panel_managed` = VALUES(`is_panel_managed`),
 `label` = VALUES(`label`),
 `route_url` = VALUES(`route_url`),
 `api_endpoint` = VALUES(`api_endpoint`),
 `icon_class` = VALUES(`icon_class`),
 `version` = VALUES(`version`),
 `has_list` = VALUES(`has_list`),
 `has_grid` = VALUES(`has_grid`),
 `default_view` = VALUES(`default_view`),
 `description` = VALUES(`description`),
 `table_name` = VALUES(`table_name`),
 `table_alias` = VALUES(`table_alias`);

-- 2. Picklists & Badge Values (198..200, 9801..9810)
INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(198, 270, 'lockout_status', 'Lockout Status', 'Account security lockout lifecycle status', 1, 1, 1, 1),
(199, 270, 'lockout_type', 'Lockout Trigger', 'Account lockout trigger categorization', 1, 1, 1, 1),
(200, 270, 'lockout_subject_type', 'Account Subject Type', 'Locked account identity type', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `label` = VALUES(`label`),
 `description` = VALUES(`description`),
 `is_active` = VALUES(`is_active`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(9801, 198, 'active',            'Active Lockout',           10, 'danger',    'bi bi-shield-lock-fill',  1, 1, 1, 1),
(9802, 198, 'unlocked_by_admin', 'Unlocked by Admin',        20, 'success',   'bi bi-shield-check',      0, 1, 1, 1),
(9803, 198, 'unlocked_by_user',  'Self-Unlocked',            30, 'info',      'bi bi-person-check',      0, 1, 1, 1),
(9804, 198, 'expired',           'Expired',                  40, 'secondary', 'bi bi-clock-history',     0, 1, 1, 1),
(9805, 199, 'brute_force',       'Brute Force (Auth / MFA)', 10, 'warning',   'bi bi-key-fill',          0, 1, 1, 1),
(9806, 199, 'ip_abuse',          'IP Address Abuse',         20, 'danger',    'bi bi-hdd-network',       0, 1, 1, 1),
(9807, 199, 'manual_admin',      'Manual Admin Lock',        30, 'purple',    'bi bi-person-fill-lock',  1, 1, 1, 1),
(9808, 200, 'admin',             'Administrator',            10, 'purple',    'bi bi-person-badge-fill', 1, 1, 1, 1),
(9809, 200, 'user',              'User',                     20, 'primary',   'bi bi-person-fill',       0, 1, 1, 1),
(9810, 200, 'customer',          'Customer',                 30, 'azure',     'bi bi-bag-check-fill',    0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `picklist_id` = VALUES(`picklist_id`),
 `value` = VALUES(`value`),
 `label` = VALUES(`label`),
 `color` = VALUES(`color`),
 `icon_class` = VALUES(`icon_class`),
 `sort_order` = VALUES(`sort_order`),
 `is_default` = VALUES(`is_default`),
 `is_active` = VALUES(`is_active`);

-- 3. Logical Form & Detail Sections
INSERT INTO `t1_core_section_records`
(`module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(270, 'incident',  'Incident & Locked Account', 'bi bi-shield-lock-fill', 10, 1, 1, 1, 1, 1),
(270, 'forensics', 'Forensics & Resolution',    'bi bi-hdd-network',      20, 0, 1, 1, 1, 1),
(270, 'system',    'System Metadata',           'bi bi-gear',             90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `sort_order` = VALUES(`sort_order`),
 `is_default` = VALUES(`is_default`);

-- 4. Field Definitions for Module 270 (account_lockouts)
INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `is_summary`, `is_quick_create`, `is_global_search`, `sort_order`,
 `picklist_id`, `relation_module`, `relation_table`, `relation_key`, `relation_label`,
 `relation_display`, `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `created_by`, `owner`)
VALUES
(270, 'login_identifier', 'lck.login_identifier', 'Login Identifier', 1001,
 1, 1, 1, 0, 0, 0, 1, 1, 1, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'username or user@example.com', 1, 1),
(270, 'status', 'lck.status', 'Lockout Status', 6001,
 1, 1, 1, 0, 0, 0, 1, 1, 0, 20,
 198, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL, 1, 1),
(270, 'lockout_type', 'lck.lockout_type', 'Lockout Trigger', 6001,
 1, 1, 1, 0, 0, 0, 1, 1, 0, 30,
 199, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'manual_admin', NULL, 1, 1),
(270, 'subject_type', 'lck.subject_type', 'Account Subject Type', 6001,
 1, 1, 1, 0, 0, 0, 1, 1, 0, 40,
 200, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'admin', NULL, 1, 1),
(270, 'subject_id', 'lck.subject_id', 'User Account', 7004,
 1, 1, 0, 0, 0, 0, 0, 1, 0, 50,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'failed_attempts_count', 'lck.failed_attempts_count', 'Failed Attempts', 2001,
 1, 1, 0, 0, 0, 0, 0, 0, 0, 60,
 NULL, NULL, NULL, NULL, NULL, NULL, '{"min":0}', NULL, '0', '0', 1, 1),
(270, 'locked_at', 'lck.locked_at', 'Locked At', 4002,
 1, 1, 0, 0, 0, 0, 0, 0, 0, 70,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'locked_until', 'lck.locked_until', 'Locked Until', 4002,
 1, 1, 0, 0, 0, 0, 1, 1, 0, 80,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'source_ips', 'lck.source_ips', 'Source IPs', 8002,
 0, 1, 0, 0, 0, 0, 0, 0, 1, 110,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[]', '["198.51.100.10"]', 1, 1),
(270, 'last_user_agent', 'lck.last_user_agent', 'User Agent', 1001,
 0, 1, 0, 0, 0, 0, 0, 0, 0, 120,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Mozilla/5.0 ...', 1, 1),
(270, 'unlocked_at', 'lck.unlocked_at', 'Unlocked At', 4002,
 1, 1, 0, 0, 0, 1, 0, 0, 0, 130,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'unlocked_by_user_id', 'lck.unlocked_by_user_id', 'Unlocked By', 7004,
 1, 1, 0, 0, 0, 1, 0, 0, 0, 140,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'unlock_note', 'lck.unlock_note', 'Resolution Note', 1002,
 0, 1, 0, 0, 0, 0, 0, 1, 1, 150,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Reason for manual lock or administrative unlock...', 1, 1),
(270, 'id', 'lck.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 0, 0, 0, 900,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'owner', 'lck.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 0, 0, 0, 910,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'co_owners', 'lck.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 0, 0, 0, 920,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'created_by', 'lck.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 0, 0, 0, 930,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'created_at', 'lck.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 0, 0, 0, 940,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'updated_at', 'lck.updated_at', 'Updated At', 4002,
 1, 1, 0, 0, 1, 1, 0, 0, 0, 950,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(270, 'special_access', 'lck.special_access', 'Access', 6010,
 1, 1, 0, 0, 1, 1, 0, 0, 0, 960,
 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
 `column_expression` = VALUES(`column_expression`),
 `label` = VALUES(`label`),
 `uitype_id` = VALUES(`uitype_id`),
 `is_sortable` = VALUES(`is_sortable`),
 `is_filterable` = VALUES(`is_filterable`),
 `is_mandatory` = VALUES(`is_mandatory`),
 `is_readonly` = VALUES(`is_readonly`),
 `is_summary` = VALUES(`is_summary`),
 `is_quick_create` = VALUES(`is_quick_create`),
 `is_global_search` = VALUES(`is_global_search`),
 `sort_order` = VALUES(`sort_order`),
 `picklist_id` = VALUES(`picklist_id`),
 `relation_module` = VALUES(`relation_module`),
 `relation_table` = VALUES(`relation_table`),
 `relation_key` = VALUES(`relation_key`),
 `relation_label` = VALUES(`relation_label`),
 `default_value` = VALUES(`default_value`),
 `placeholder` = VALUES(`placeholder`);

-- Bind fields to their logical sections
UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = f.module_id AND s.name = 'incident'
SET f.section_id = s.id
WHERE f.module_id = 270 AND f.sort_order < 100;

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = f.module_id AND s.name = 'forensics'
SET f.section_id = s.id
WHERE f.module_id = 270 AND f.sort_order BETWEEN 100 AND 899;

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = f.module_id AND s.name = 'system'
SET f.section_id = s.id
WHERE f.module_id = 270 AND f.sort_order >= 900;

-- 5. System Filters for Module 270 DataGrid
INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `special_access`, `created_by`, `owner`)
VALUES
(270, 'all', 'All Lockouts', 'bi bi-shield-lock',
 CONCAT('["login_identifier","status","lockout_type","subject_type","subject_id",',
        '"failed_attempts_count","source_ips","locked_at","locked_until"]'),
 'locked_at', 'DESC', 25, 1, 1, 'public', NULL, 1, 1, 1),
(270, 'active_lockouts', 'Active Lockouts', 'bi bi-shield-lock-fill',
 CONCAT('["login_identifier","status","lockout_type","subject_type","subject_id",',
        '"failed_attempts_count","source_ips","locked_at","locked_until"]'),
 'locked_at', 'DESC', 25, 0, 1, 'public',
 '[{"field":"status","operator":"=","value":"active"}]', 1, 1, 1),
(270, 'manual_and_ip', 'Manual & IP Locks', 'bi bi-hdd-network',
 CONCAT('["login_identifier","status","lockout_type","subject_type","subject_id",',
        '"source_ips","locked_at","locked_until","unlock_note"]'),
 'locked_at', 'DESC', 25, 0, 1, 'public',
 '[{"field":"lockout_type","operator":"in","value":["manual_admin","ip_abuse"]}]', 1, 1, 1),
(270, 'resolved_lockouts', 'Unlocked & Expired', 'bi bi-shield-check',
 CONCAT('["login_identifier","status","lockout_type","subject_id","unlocked_by_user_id",',
        '"unlocked_at","unlock_note","locked_at"]'),
 'locked_at', 'DESC', 25, 0, 1, 'public',
 '[{"field":"status","operator":"in","value":["unlocked_by_admin","unlocked_by_user","expired"]}]', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `visible_fields` = VALUES(`visible_fields`),
 `default_sort` = VALUES(`default_sort`),
 `default_order` = VALUES(`default_order`),
 `is_default` = VALUES(`is_default`),
 `conditions` = VALUES(`conditions`);

-- 6. Actions Catalog (Single & Bulk Unlock)
INSERT INTO `t1_core_action_records`
(`id`, `module_id`, `name`, `label`, `category`, `target_type`, `handler_key`,
 `icon_class`, `button_class`, `confirmation_required`, `confirmation_message`,
 `sort_order`, `is_active`, `is_system`, `special_access`, `created_by`, `owner`)
VALUES
(45, 270, 'unlock_lockout', 'Unlock Account', 'record_detail', 'single', 'engine-action-unlock-lockout',
 'bi bi-unlock-fill', 'dropdown-item text-success', 1,
 'Are you sure you want to unlock this account lockout?', 10, 1, 1, 1, 1, 1),
(46, 270, 'bulk_unlock_lockouts', 'Unlock Selected', 'grid_bulk', 'bulk', 'engine-bulk-unlock-lockouts',
 'bi bi-unlock-fill', 'btn-outline-success', 1,
 'Are you sure you want to unlock all selected account lockouts?', 15, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `name` = VALUES(`name`),
 `label` = VALUES(`label`),
 `category` = VALUES(`category`),
 `target_type` = VALUES(`target_type`),
 `handler_key` = VALUES(`handler_key`),
 `icon_class` = VALUES(`icon_class`),
 `button_class` = VALUES(`button_class`),
 `confirmation_required` = VALUES(`confirmation_required`),
 `confirmation_message` = VALUES(`confirmation_message`),
 `is_active` = VALUES(`is_active`);

-- 7. CBAC Profile Permissions for Module 270 (Administrator #1 & Viewer #2)
INSERT INTO `t1_core_profile_modules`
(`profile_id`, `module_id`, `module_name`, `tier_id`,
 `can_view`, `can_create`, `can_edit`, `can_delete`, `can_export`, `can_import`)
VALUES
(1, 270, 'account_lockouts', 1, 1, 1, 1, 1, 1, 1),
(2, 270, 'account_lockouts', 1, 1, 0, 0, 0, 1, 0)
ON DUPLICATE KEY UPDATE
 `module_id` = VALUES(`module_id`),
 `can_view` = VALUES(`can_view`),
 `can_create` = VALUES(`can_create`),
 `can_edit` = VALUES(`can_edit`),
 `can_delete` = VALUES(`can_delete`);

INSERT INTO `t1_core_profile_fields`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`)
SELECT 1, 270, 'account_lockouts', 1, f.field_key,
       CASE WHEN f.is_readonly = 1 THEN 'view' ELSE 'edit' END
FROM `t1_core_field_records` f
WHERE f.module_id = 270
ON DUPLICATE KEY UPDATE `permission` = VALUES(`permission`);

INSERT INTO `t1_core_profile_fields`
(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`)
SELECT 2, 270, 'account_lockouts', 1, f.field_key, 'view'
FROM `t1_core_field_records` f
WHERE f.module_id = 270
ON DUPLICATE KEY UPDATE `permission` = VALUES(`permission`);

INSERT INTO `t1_core_profile_actions`
(`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`)
VALUES
(1, 1, 'account_lockouts', 'unlock_lockout', 1),
(1, 1, 'account_lockouts', 'bulk_unlock_lockouts', 1),
(1, 1, '', 'unlock_account', 1),
(2, 1, 'account_lockouts', 'unlock_lockout', 0),
(2, 1, 'account_lockouts', 'bulk_unlock_lockouts', 0)
ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`);

-- 8. Pre-installed Monitoring Widgets & Default 12/12 Gridstack Layout
INSERT INTO `t1_core_widget_records`
(`id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, `min_w`, `max_w`, `min_h`, `max_h`,
 `is_resizable`, `is_movable`, `is_active`, `is_system`, `status`, `target_tier`, `description`,
 `default_params`, `special_access`, `created_by`, `owner`)
VALUES
(70, 'lockout_security_kpi_summary', 'Lockout KPI & Adaptive Policy', 'security',
 'App\\Modules\\Panel\\Security\\AccountLockouts\\Presentation\\Widgets\\LockoutSecurityKpiWidgetRenderer',
 12, 3, 6, 12, 2, 6, 1, 1, 1, 1, 'active', 'all',
 'Real-time lockout KPI counters and active adaptive protection thresholds',
 '{"source_module":"account_lockouts"}', 1, 1, 1),
(71, 'lockout_incidents_timeline_chart', 'Lockout Incidents Timeline', 'security',
 'App\\Modules\\Panel\\Security\\AccountLockouts\\Presentation\\Widgets\\LockoutTimelineChartWidgetRenderer',
 6, 5, 4, 12, 4, 10, 1, 1, 1, 1, 'active', 'all',
 'Daily lockout trend grouped by brute force, IP abuse, and manual lockouts',
 '{"days":14,"date_range":"14d","chart_type":"stacked_bar","source_module":"account_lockouts"}', 1, 1, 1),
(72, 'lockout_status_breakdown_chart', 'Lockout Breakdown by Status', 'security',
 'App\\Modules\\Panel\\Security\\AccountLockouts\\Presentation\\Widgets\\LockoutBreakdownChartWidgetRenderer',
 6, 5, 4, 12, 4, 10, 1, 1, 1, 1, 'active', 'all',
 'Distribution of lockouts by status with interactive drill-down to the CRUD list',
 '{"date_range":"30d","chart_type":"doughnut","source_module":"account_lockouts"}', 1, 1, 1),
(73, 'lockout_active_threats_list', 'Active Lockouts & Top Blocked IPs', 'security',
 'App\\Modules\\Panel\\Security\\AccountLockouts\\Presentation\\Widgets\\LockoutActiveThreatsWidgetRenderer',
 12, 5, 6, 12, 4, 12, 1, 1, 1, 1, 'active', 'all',
 'Live active lockouts queue with instant unlock and top aggressive source IPs',
 '{"limit":10,"source_module":"account_lockouts"}', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `category` = VALUES(`category`),
 `handler_class` = VALUES(`handler_class`),
 `default_w` = VALUES(`default_w`),
 `default_h` = VALUES(`default_h`),
 `min_w` = VALUES(`min_w`),
 `max_w` = VALUES(`max_w`),
 `min_h` = VALUES(`min_h`),
 `max_h` = VALUES(`max_h`),
 `target_tier` = VALUES(`target_tier`),
 `description` = VALUES(`description`),
 `default_params` = VALUES(`default_params`),
 `is_active` = VALUES(`is_active`);

INSERT INTO `t1_core_relation_grid_records`
(`name`, `label`, `module_id`, `widget_id`, `pos_x`, `pos_y`, `width`, `height`,
 `is_locked`, `widget_params`, `is_active`, `status`, `sort_order`, `special_access`, `created_by`, `owner`)
SELECT 'rel_account_lockouts_lockout_security_kpi_summary', w.label, 270, w.id,
       0, 0, 12, 3, 0, w.default_params, 1, 'active', 10, 1, 1, 1
FROM `t1_core_widget_records` w WHERE w.name = 'lockout_security_kpi_summary'
ON DUPLICATE KEY UPDATE `pos_x` = VALUES(`pos_x`), `pos_y` = VALUES(`pos_y`),
 `width` = VALUES(`width`), `height` = VALUES(`height`), `widget_id` = VALUES(`widget_id`);

INSERT INTO `t1_core_relation_grid_records`
(`name`, `label`, `module_id`, `widget_id`, `pos_x`, `pos_y`, `width`, `height`,
 `is_locked`, `widget_params`, `is_active`, `status`, `sort_order`, `special_access`, `created_by`, `owner`)
SELECT 'rel_account_lockouts_lockout_incidents_timeline_chart', w.label, 270, w.id,
       0, 3, 6, 5, 0, w.default_params, 1, 'active', 20, 1, 1, 1
FROM `t1_core_widget_records` w WHERE w.name = 'lockout_incidents_timeline_chart'
ON DUPLICATE KEY UPDATE `pos_x` = VALUES(`pos_x`), `pos_y` = VALUES(`pos_y`),
 `width` = VALUES(`width`), `height` = VALUES(`height`), `widget_id` = VALUES(`widget_id`);

INSERT INTO `t1_core_relation_grid_records`
(`name`, `label`, `module_id`, `widget_id`, `pos_x`, `pos_y`, `width`, `height`,
 `is_locked`, `widget_params`, `is_active`, `status`, `sort_order`, `special_access`, `created_by`, `owner`)
SELECT 'rel_account_lockouts_lockout_status_breakdown_chart', w.label, 270, w.id,
       6, 3, 6, 5, 0, w.default_params, 1, 'active', 30, 1, 1, 1
FROM `t1_core_widget_records` w WHERE w.name = 'lockout_status_breakdown_chart'
ON DUPLICATE KEY UPDATE `pos_x` = VALUES(`pos_x`), `pos_y` = VALUES(`pos_y`),
 `width` = VALUES(`width`), `height` = VALUES(`height`), `widget_id` = VALUES(`widget_id`);

INSERT INTO `t1_core_relation_grid_records`
(`name`, `label`, `module_id`, `widget_id`, `pos_x`, `pos_y`, `width`, `height`,
 `is_locked`, `widget_params`, `is_active`, `status`, `sort_order`, `special_access`, `created_by`, `owner`)
SELECT 'rel_account_lockouts_lockout_active_threats_list', w.label, 270, w.id,
       0, 8, 12, 5, 0, w.default_params, 1, 'active', 40, 1, 1, 1
FROM `t1_core_widget_records` w WHERE w.name = 'lockout_active_threats_list'
ON DUPLICATE KEY UPDATE `pos_x` = VALUES(`pos_x`), `pos_y` = VALUES(`pos_y`),
 `width` = VALUES(`width`), `height` = VALUES(`height`), `widget_id` = VALUES(`widget_id`);

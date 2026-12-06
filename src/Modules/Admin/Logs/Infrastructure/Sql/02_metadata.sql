-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Logs - Field Metadata for Cron Logs (6) & API Logs (45)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(6,'id',               'lc.id',               'ID',            2003,1,1,0,0,1,1,10,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6,'job_id',           'lc.job_id',           'Job',           7001,1,1,0,0,1,1,20,NULL,
 'automation_cron','p_mod_cron_records','id','label',NULL,NULL,NULL,NULL,NULL,1,1),
(6,'status',           'lc.status',           'Status',        8001,1,1,0,0,1,1,30,189,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6,'duration_ms',      'lc.duration_ms',      'Duration (ms)', 2001,1,0,0,0,1,1,40,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6,'memory_peak_bytes','lc.memory_peak_bytes','Memory (bytes)',2003,1,0,0,0,1,1,50,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6,'output_log',       'lc.output_log',       'Output Log',    1002,0,0,0,0,1,1,55,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6,'error_message',    'lc.error_message',    'Error',         1002,0,0,0,0,1,1,60,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6,'created_at',       'lc.created_at',       'Created At',    4002,1,1,0,0,1,1,70,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6, 'special_access', 'lc.special_access','Access',6001,1,1,0,0,1,1,960,80,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,'1',NULL,1,1),
(45,'id',                'lapi.id',                'ID',               2003,1,1,0,0,1,1,10,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'request_id',        'lapi.request_id',        'Request ID',       1001,1,1,0,0,0,1,20,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'http_method',       'lapi.http_method',       'Method',           6001,1,1,0,0,0,1,30,
 187,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'route_pattern',     'lapi.route_pattern',     'Route',            1001,1,1,0,0,0,1,40,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'request_uri',       'lapi.request_uri',       'URI',              1001,1,1,0,0,0,1,50,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'status_code',       'lapi.status_code',       'Status',           8001,1,1,0,0,0,1,60,
 193,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'duration_ms',       'lapi.duration_ms',       'Duration (ms)',        2001,1,1,0,0,0,1,70,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'memory_peak_bytes', 'lapi.memory_peak_bytes', 'RAM (B)',          2001,1,1,0,0,0,1,80,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'response_bytes',    'lapi.response_bytes',    'Size (B)',      2001,1,1,0,0,0,1,90,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'ip_address',        'lapi.ip_address',        'IP Address',         1004,1,1,0,0,0,1,100,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'user_agent',        'lapi.user_agent',        'User Agent',       1001,0,1,0,0,0,1,110,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'user_id',           'lapi.user_id',           'User',             7004,1,1,0,0,0,1,120,
 NULL,'system_users','p_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(45,'log_level',         'lapi.log_level',         'Level',           8001,1,1,0,0,0,1,130,
 194,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'is_slow',           'lapi.is_slow',           'Slow',            5001,1,1,0,0,0,1,140,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'is_error',          'lapi.is_error',          'Error',            5001,1,1,0,0,0,1,150,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'is_aborted',        'lapi.is_aborted',        'Aborted',        5001,1,1,0,0,0,1,160,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'has_payload_dump',  'lapi.has_payload_dump',  'Payload Dump',   5001,1,1,0,0,0,1,170,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45,'created_at',        'lapi.created_at',        'Date & Time',      4002,1,1,0,0,0,1,180,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(45, 'special_access', 'lapi.special_access','Access',6001,1,1,0,0,1,1,960,80,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,'1',NULL,1,1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `uitype_id` = VALUES(`uitype_id`),
 `picklist_id` = VALUES(`picklist_id`),
 `relation_module` = VALUES(`relation_module`),
 `relation_table` = VALUES(`relation_table`),
 `relation_key` = VALUES(`relation_key`),
 `relation_label` = VALUES(`relation_label`);

-- CRON run outcome columns are booleans (`1` success / `0` failure): bind them to the Success / Failed dictionary
-- (#189) instead of the textual `cron_job_status` list (#10) whose options never match the stored value.
UPDATE `p_core_field_records`
SET `picklist_id` = 189
WHERE `picklist_id` = 10
  AND ((`module_id` = 6 AND `field_key` = 'status') OR (`module_id` = 7 AND `field_key` = 'last_status'));

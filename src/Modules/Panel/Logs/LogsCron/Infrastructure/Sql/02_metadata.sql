-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(6,'id',               'lc.id',               'ID',            2003,1,1,0,0,1,1,10,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(6,'job_id',           'lc.job_id',           'Job',           7001,1,1,0,0,1,1,20,NULL,
 'automation_cron','t1_mod_cron_records','id','label',NULL,NULL,NULL,NULL,NULL,1,1),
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
 NULL,NULL,NULL,'1',NULL,1,1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `uitype_id` = VALUES(`uitype_id`),
 `picklist_id` = VALUES(`picklist_id`),
 `relation_module` = VALUES(`relation_module`),
 `relation_table` = VALUES(`relation_table`),
 `relation_key` = VALUES(`relation_key`),
 `relation_label` = VALUES(`relation_label`);

UPDATE `t1_core_field_records`
SET `picklist_id` = 189
WHERE `picklist_id` = 10
  AND ((`module_id` = 6 AND `field_key` = 'status') OR (`module_id` = 7 AND `field_key` = 'last_status'));

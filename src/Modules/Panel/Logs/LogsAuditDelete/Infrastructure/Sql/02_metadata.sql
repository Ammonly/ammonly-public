-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(15,'id',         'ad.id',         'ID',        2003,1,1,0,0,1,1,10,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,1,1),
(15,'module_name','ad.module_name','Module',    1001,1,1,0,0,1,1,20,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,1,1),
(15,'record_id',  'ad.record_id',  'Record ID', 2003,1,1,0,0,1,1,30,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,1,1),
(15,'snapshot',   'ad.snapshot',   'Snapshot',  8002,0,0,0,0,1,1,40,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,1,1),
(15,'actor_id',   'ad.actor_id',   'Actor',     7004,1,1,0,0,1,1,50,NULL,
 'system_users','t1_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(15,'ip_address', 'ad.ip_address', 'IP Address',1004,1,1,0,0,1,1,60,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,1,1),
(15,'created_at', 'ad.created_at', 'Created At',4002,1,1,0,0,1,1,70,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,1,1),
(15, 'special_access', 'ad.special_access','Access',6001,1,1,0,0,1,1,960,80,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,'1',NULL,1,1)
ON DUPLICATE KEY UPDATE
 label = VALUES(label),
 uitype_id = VALUES(uitype_id),
 picklist_id = VALUES(picklist_id),
 relation_module = VALUES(relation_module),
 relation_table = VALUES(relation_table),
 relation_key = VALUES(relation_key),
 relation_label = VALUES(relation_label);

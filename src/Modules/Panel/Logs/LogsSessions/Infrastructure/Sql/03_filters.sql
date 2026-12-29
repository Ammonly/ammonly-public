-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`created_by`,`owner`)
VALUES
(5, 'all','All', 'bi bi-person-lines-fill',
 CONCAT(
     '["user_id","user_type","end_reason","ip_address","country_code","device_type",',
     '"browser_family","request_count","duration_seconds","last_path","created_at"]'
 ),
 'id','DESC',15,1,1,'public',NULL,1,1),
(5, 'active','Active Now', 'bi bi-record-circle-fill',
 CONCAT(
     '["user_id","user_type","ip_address","country_code","device_type",',
     '"browser_family","request_count","last_path","last_activity","created_at"]'
 ),
 'last_activity','DESC',15,0,1,'public','[{"field":"end_reason","operator":"=","value":"active"}]',1,1),
(5, 'ended','Ended History', 'bi bi-clock-history',
 CONCAT(
     '["user_id","user_type","end_reason","duration_seconds","request_count",',
     '"ip_address","country_code","device_type","created_at","ended_at"]'
 ),
 'ended_at','DESC',15,0,1,'public','[{"field":"end_reason","operator":"!=","value":"active"}]',1,1),
(5, 'guests','Guests', 'bi bi-person-dash',
 '["ip_address","country_code","device_type","browser_family","request_count","last_path","end_reason","created_at"]',
 'id','DESC',15,0,1,'public','[{"field":"user_type","operator":"=","value":"guest"}]',1,1),
(5, 'customers','Customers', 'bi bi-bag-check-fill',
 '["user_id","end_reason","ip_address","country_code","device_type","duration_seconds","last_activity","created_at"]',
 'id','DESC',15,0,1,'public','[{"field":"user_type","operator":"=","value":"customer"}]',1,
 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);

-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`created_by`,`owner`)
VALUES
(118,'all','All Visitors', 'bi bi-person-walking',
 CONCAT(
     '["request_path","event_category","http_method","status_code","search_query",',
     '"referrer_host","ip_address","country_code","device_type","browser_family","is_bot","created_at"]'
 ),
 'id','DESC',20,1,1,'public',NULL,1,1),
(118,'humans','Human Visitors', 'bi bi-person-check',
 CONCAT(
     '["request_path","event_category","search_query","referrer_host","utm_source",',
     '"ip_address","country_code","device_type","browser_family","duration_ms","created_at"]'
 ),
 'id','DESC',20,0,1,'public','[{"field":"is_bot","operator":"=","value":0}]',1,1),
(118,'bots','Bots & Crawlers', 'bi bi-robot',
 '["request_path","http_method","status_code","ip_address","country_code","browser_family","duration_ms","created_at"]',
 'id','DESC',20,0,1,'public','[{"field":"is_bot","operator":"=","value":1}]',1,
 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);

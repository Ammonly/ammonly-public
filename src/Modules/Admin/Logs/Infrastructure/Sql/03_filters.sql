-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Logs - Filter Definitions (Modules: 4, 5, 6, 12, 13, 14, 15, 45)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`co_owners`,`created_by`,`owner`)
VALUES
(4, 'all','All', 'bi bi-shield-lock',
 CONCAT(
     '["event_type","user_id","login_identifier","auth_method","mfa_used","status",',
     '"failure_reason","ip_address","country_code","device_type","browser_family","created_at"]'
 ),
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(402, 'all','All', 'bi bi-shield-lock',
 CONCAT(
     '["event_type","user_id","login_identifier","auth_method","mfa_used","status",',
     '"failure_reason","ip_address","country_code","device_type","browser_family","created_at"]'
 ),
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(403, 'all','All', 'bi bi-shield-lock',
 CONCAT(
     '["event_type","user_id","login_identifier","auth_method","mfa_used","status",',
     '"failure_reason","ip_address","country_code","device_type","browser_family","created_at"]'
 ),
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(5, 'all','All', 'bi bi-person-lines-fill',
 CONCAT(
     '["user_id","user_type","end_reason","ip_address","country_code","device_type",',
     '"browser_family","request_count","duration_seconds","last_path","created_at"]'
 ),
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(5, 'active','Active Now', 'bi bi-record-circle-fill',
 CONCAT(
     '["user_id","user_type","ip_address","country_code","device_type",',
     '"browser_family","request_count","last_path","last_activity","created_at"]'
 ),
 'last_activity','DESC',15,0,1,'public','[{"field":"end_reason","operator":"=","value":"active"}]',NULL,1,1),
(5, 'ended','Ended History', 'bi bi-clock-history',
 CONCAT(
     '["user_id","user_type","end_reason","duration_seconds","request_count",',
     '"ip_address","country_code","device_type","created_at","ended_at"]'
 ),
 'ended_at','DESC',15,0,1,'public','[{"field":"end_reason","operator":"!=","value":"active"}]',NULL,1,1),
(5, 'guests','Guests', 'bi bi-person-dash',
 '["ip_address","country_code","device_type","browser_family","request_count","last_path","end_reason","created_at"]',
 'id','DESC',15,0,1,'public','[{"field":"user_type","operator":"=","value":"guest"}]',NULL,1,1),
(5, 'customers','Customers', 'bi bi-bag-check-fill',
 '["user_id","end_reason","ip_address","country_code","device_type","duration_seconds","last_activity","created_at"]',
 'id','DESC',15,0,1,'public','[{"field":"user_type","operator":"=","value":"customer"}]',NULL,1,1),
(6, 'all','All', 'bi bi-clock-history',
 '["job_id","status","duration_ms","memory_peak_bytes","error_message","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(12,'all','All', 'bi bi-clipboard-data',
 '["module_name","record_id","actor_id","ip_address","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(13,'all','All', 'bi bi-box-arrow-in-right',
 '["module_name","record_id","actor_id","ip_address","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(14,'all','All', 'bi bi-journal-text',
 '["field_key","module_name","record_id","old_value","new_value","actor_id","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(15,'all','All', 'bi bi-cloud-arrow-down',
 '["module_name","record_id","actor_id","ip_address","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(119,'all','All', 'bi bi-lightning-charge',
 '["module_name","action_name","file_type","filename","is_downloaded","download_count","actor_id","created_at"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(118,'all','All Visitors', 'bi bi-person-walking',
 CONCAT(
     '["request_path","event_category","http_method","status_code","search_query",',
     '"referrer_host","ip_address","country_code","device_type","browser_family","is_bot","created_at"]'
 ),
 'id','DESC',20,1,1,'public',NULL,NULL,1,1),
(118,'humans','Human Visitors', 'bi bi-person-check',
 CONCAT(
     '["request_path","event_category","search_query","referrer_host","utm_source",',
     '"ip_address","country_code","device_type","browser_family","duration_ms","created_at"]'
 ),
 'id','DESC',20,0,1,'public','[{"field":"is_bot","operator":"=","value":0}]',NULL,1,1),
(118,'bots','Bots & Crawlers', 'bi bi-robot',
 '["request_path","http_method","status_code","ip_address","country_code","browser_family","duration_ms","created_at"]',
 'id','DESC',20,0,1,'public','[{"field":"is_bot","operator":"=","value":1}]',NULL,1,1),
(45, 'all', 'All', 'bi bi-activity',
 '["route_pattern","http_method","status_code","duration_ms","ip_address","user_id","created_at","special_access"]',
 'id', 'DESC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(45, 'slow', 'Slow', 'bi bi-hourglass-split',
 '["route_pattern","duration_ms","http_method","status_code","ip_address","created_at","special_access"]',
 'duration_ms', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_slow","operator":"=","value":1}]', NULL, 1, 1),
(45, 'errors_5xx', '5xx Server Errors', 'bi bi-bug',
 '["route_pattern","status_code","http_method","duration_ms","ip_address","user_id","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"status_code","operator":">=","value":500}]', NULL, 1, 1),
(45, 'errors_4xx', '4xx Request Errors', 'bi bi-exclamation-triangle',
 '["route_pattern","status_code","http_method","duration_ms","ip_address","user_id","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_error","operator":"=","value":1},{"field":"status_code","operator":"<","value":500}]', NULL, 1, 1),
(45, 'unanswered', 'Timeout', 'bi bi-slash-circle',
 '["route_pattern","status_code","duration_ms","ip_address","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_aborted","operator":"=","value":1}]', NULL, 1, 1),
(45, 'heavy_memory', 'Memory', 'bi bi-cpu',
 '["route_pattern","memory_peak_bytes","http_method","status_code","duration_ms","created_at","special_access"]',
 'memory_peak_bytes', 'DESC', 15, 0, 1, 'public',
 '[{"field":"memory_peak_bytes","operator":">","value":33554432}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);

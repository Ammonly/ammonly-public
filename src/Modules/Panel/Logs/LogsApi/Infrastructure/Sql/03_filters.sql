-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`created_by`,`owner`)
VALUES
(45, 'all', 'All', 'bi bi-activity',
 '["route_pattern","http_method","status_code","duration_ms","ip_address","user_id","created_at","special_access"]',
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(45, 'slow', 'Slow', 'bi bi-hourglass-split',
 '["route_pattern","duration_ms","http_method","status_code","ip_address","created_at","special_access"]',
 'duration_ms', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_slow","operator":"=","value":1}]', 1, 1),
(45, 'errors_5xx', '5xx Server Errors', 'bi bi-bug',
 '["route_pattern","status_code","http_method","duration_ms","ip_address","user_id","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"status_code","operator":">=","value":500}]', 1, 1),
(45, 'errors_4xx', '4xx Request Errors', 'bi bi-exclamation-triangle',
 '["route_pattern","status_code","http_method","duration_ms","ip_address","user_id","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_error","operator":"=","value":1},{"field":"status_code","operator":"<","value":500}]', 1, 1),
(45, 'unanswered', 'Timeout', 'bi bi-slash-circle',
 '["route_pattern","status_code","duration_ms","ip_address","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_aborted","operator":"=","value":1}]', 1, 1),
(45, 'heavy_memory', 'Memory', 'bi bi-cpu',
 '["route_pattern","memory_peak_bytes","http_method","status_code","duration_ms","created_at","special_access"]',
 'memory_peak_bytes', 'DESC', 15, 0, 1, 'public',
 '[{"field":"memory_peak_bytes","operator":">","value":33554432}]', 1,
 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);

-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`created_by`,`owner`)
VALUES
(4, 'all','All', 'bi bi-shield-lock',
 CONCAT(
     '["event_type","user_id","login_identifier","auth_method","mfa_used","status",',
     '"failure_reason","ip_address","country_code","device_type","browser_family","created_at"]'
 ),
 'id','DESC',15,1,1,'public',NULL,1,1),
(403, 'all','All', 'bi bi-shield-lock',
 CONCAT(
     '["event_type","user_id","login_identifier","auth_method","mfa_used","status",',
     '"failure_reason","ip_address","country_code","device_type","browser_family","created_at"]'
 ),
 'id','DESC',15,1,1,'public',NULL,1,1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);
